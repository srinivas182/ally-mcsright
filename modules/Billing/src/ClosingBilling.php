<?php

declare(strict_types=1);

namespace Modules\Billing;

use Illuminate\Support\Facades\DB;
use Modules\Billing\Gateway\PaymentGateway;
use Modules\Billing\Models\AgentSubscription;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Events\TenantClosing;
use Modules\Core\Tenancy\Events\TenantReactivated;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use RuntimeException;

/**
 * Closing a brokerage stops its payments (Dec 2026). When HQ (or the owner) closes a brokerage, its own RightAlly
 * subscription and every agent plan it pays through the payment provider are set to end at the close of the period
 * already paid, so nobody is charged again. Reopening within the 30 days switches them back on, as they were.
 *
 * Plans marked "closing" end for good when the provider says so. If the provider can't be reached, the plan is marked
 * "unstopped" and shows in HQ's To do, so HQ stops it by hand.
 */
final class ClosingBilling
{
    /** The plan is set to end at the close of its paid period because its brokerage closed. */
    public const CLOSING = 'closing';

    /** The provider could not be told to stop it: HQ must stop it by hand. */
    public const UNSTOPPED = 'unstopped';

    public function __construct(private readonly PaymentGateway $gateway, private readonly TenantContext $tenants) {}

    public function onClosing(TenantClosing $event): void
    {
        $tenant = Tenant::query()->find($event->tenantId);
        if (! $tenant instanceof Tenant) {
            return;
        }
        $control = DB::connection(Connections::control());
        $stopped = 0;
        $failed = 0;
        foreach ($control->table('billing_tenant_subscriptions')->where('tenant_id', $tenant->id)->whereIn('status', ['active', 'grace'])->get() as $sub) {
            $ok = $this->stop((string) $sub->gateway_ref);
            $control->table('billing_tenant_subscriptions')->where('id', $sub->id)->update(['status' => $ok ? self::CLOSING : self::UNSTOPPED, 'updated_at' => now()]);
            $ok ? $stopped++ : $failed++;
        }
        $this->tenants->runAs($tenant, function () use (&$stopped, &$failed): void {
            foreach (AgentSubscription::query()->whereIn('status', ['active', 'grace'])->get() as $sub) {
                if (! self::paid($sub)) {
                    continue;
                }
                $ok = $this->stop((string) $sub->gateway_ref);
                $sub->update(['status' => $ok ? self::CLOSING : self::UNSTOPPED]);
                $ok ? $stopped++ : $failed++;
            }
        });
        app(AuditLogger::class)->record('billing.brokerage.closing_stopped', metadata: ['stopped' => $stopped, 'failed' => $failed, 'by' => $event->byUserId],
            severity: $failed > 0 ? 'warning' : 'notice', tenantId: $tenant->id);
    }

    public function onReactivated(TenantReactivated $event): void
    {
        $tenant = Tenant::query()->find($event->tenantId);
        if (! $tenant instanceof Tenant) {
            return;
        }
        $control = DB::connection(Connections::control());
        $resumed = 0;
        foreach ($control->table('billing_tenant_subscriptions')->where('tenant_id', $tenant->id)->where('status', self::CLOSING)->get() as $sub) {
            if ($this->resume((string) $sub->gateway_ref)) {
                $control->table('billing_tenant_subscriptions')->where('id', $sub->id)->update(['status' => 'active', 'updated_at' => now()]);
                $resumed++;
            }
        }
        $this->tenants->runAs($tenant, function () use (&$resumed): void {
            foreach (AgentSubscription::query()->where('status', self::CLOSING)->get() as $sub) {
                if ($this->resume((string) $sub->gateway_ref)) {
                    $sub->update(['status' => 'active']);
                    $resumed++;
                }
            }
        });
        app(AuditLogger::class)->record('billing.brokerage.reopened_resumed', metadata: ['resumed' => $resumed, 'by' => $event->byUserId], severity: 'notice', tenantId: $tenant->id);
    }

    /** A plan the payment provider charges (not one covered by the brokerage or sponsored). */
    private static function paid(AgentSubscription $sub): bool
    {
        return ! $sub->covered && ! $sub->sponsored && $sub->gateway_ref !== null && ! in_array($sub->gateway_ref, ['', 'sponsored', 'covered'], true);
    }

    private function stop(string $ref): bool
    {
        if ($ref === '') {
            return true; // nothing at the provider to stop
        }
        try {
            $this->gateway->cancelAtPeriodEnd($ref);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    private function resume(string $ref): bool
    {
        if ($ref === '') {
            return true;
        }
        try {
            $this->gateway->resume($ref);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }
}
