<?php

declare(strict_types=1);

namespace Modules\Billing;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Billing\Gateway\PaymentGateway;
use Modules\Billing\Models\AgentSubscription;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Core\Identity\Events\UserDeactivated;
use Modules\Core\Identity\Events\UserReactivated;
use Modules\Core\Notices\Notices;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Host;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use RuntimeException;

/**
 * An agent leaves the brokerage, or comes back (owner's request, Dec 2026).
 *
 * Leaving (the broker deactivates them): a plan the agent pays for stops renewing (they keep nothing past today, as
 * they can no longer sign in, and are not charged again; this month is not refunded), a seat the brokerage's package
 * covered is freed for another agent, and a seat the broker sponsored ends. The agent is told by email.
 *
 * Coming back (the broker reactivates the same account): their website, contacts, history and place in the
 * genealogy are as they left them. Where agents pay, they get a fresh grace period counted from today to choose a
 * plan again.
 */
final class AgentLeft
{
    public function __construct(private readonly PaymentGateway $gateway, private readonly TenantContext $tenants) {}

    public function onDeactivated(UserDeactivated $event): void
    {
        $this->inTenant($event->tenantId, function () use ($event): void {
            $agent = User::query()->find($event->userId);
            if ($agent instanceof User) {
                $this->stop($agent, $event->byUserId);
            }
        });
    }

    /**
     * Daily safety net, and the catch-up for agents who left before this existed: any departed agent whose plan is
     * still running in this brokerage is stopped. Returns who was stopped (for HQ's list).
     *
     * @return list<string>
     */
    public function stopDeparted(): array
    {
        $ids = AgentSubscription::query()->whereIn('status', ['active', 'grace'])->pluck('user_id')->all();
        $out = [];
        foreach (User::query()->whereIn('id', $ids)->where('kind', UserKind::Agent)->whereIn('status', [UserStatus::Deactivated])->get() as $agent) {
            if ($this->stop($agent, null)) {
                $out[] = $agent->name;
            }
        }

        return $out;
    }

    /** Stops the departed agent's running plan or seat. Returns false when there was nothing to stop. */
    public function stop(User $agent, ?int $by): bool
    {
        if (! $agent->isKind(UserKind::Agent)) {
            return false;
        }
        $sub = AgentSubscription::query()->where('user_id', $agent->id)->whereIn('status', ['active', 'grace'])->latest('id')->first();
        if ($sub === null) {
            return false;
        }
        $paid = ! $sub->covered && ! $sub->sponsored && $sub->gateway_ref !== null && ! in_array($sub->gateway_ref, ['', 'sponsored', 'covered'], true);
        $stopped = true;
        if ($paid) {
            try {
                $this->gateway->cancelAtPeriodEnd((string) $sub->gateway_ref);
            } catch (RuntimeException $e) {
                $stopped = false;
                // The agent must not be charged again: the owners are asked to stop it by hand.
                foreach (User::query()->where('kind', UserKind::Owner)->where('status', UserStatus::Active)->get() as $owner) {
                    app(Notices::class)->add($owner, 'billing_problem', "Stop {$agent->name}'s RightAlly plan",
                        "{$agent->name} left, but the payment provider didn't stop their plan ({$e->getMessage()}). Ask RightAlly support to cancel it so they aren't charged again.", '/users', true);
                }
            }
        }
        $sub->update(['status' => 'ended']);
        app(AuditLogger::class)->record('billing.agent_left', $agent, metadata: ['subscription' => $sub->ulid, 'paid' => $paid, 'stopped' => $stopped,
            'covered' => (bool) $sub->covered, 'by' => $by], severity: $stopped ? 'notice' : 'warning', label: $agent->name);
        if ($paid && $stopped) {
            $brokerage = (string) $this->tenants->current()->name;
            $agent->notify(new RefundMail("Your RightAlly plan with {$brokerage} is cancelled",
                "{$brokerage} has closed your RightAlly account, so your plan is cancelled and you won't be charged again. If you join {$brokerage} again, ask them to reopen your account: your website, contacts and history will be as you left them."));
        }

        return true;
    }

    public function onReactivated(UserReactivated $event): void
    {
        $this->inTenant($event->tenantId, function () use ($event): void {
            $agent = User::query()->find($event->userId);
            if (! $agent instanceof User || ! $agent->isKind(UserKind::Agent)) {
                return;
            }
            DB::connection(Connections::cell())->table('billing_seat_rejoins')->updateOrInsert(['tenant_id' => $this->tenants->id(), 'user_id' => $agent->id],
                ['rejoined_at' => CarbonImmutable::now(), 'updated_at' => now(), 'created_at' => now()]);
            app(AuditLogger::class)->record('billing.agent_rejoined', $agent, metadata: ['by' => $event->byUserId], severity: 'notice', label: $agent->name);
            $tenant = $this->tenants->current();
            $ends = app(SeatGrace::class)->ends($agent);
            $agent->notify(new RefundMail("Welcome back to {$tenant->name}",
                "{$tenant->name} has reopened your RightAlly account. Sign in at https://".Host::platformHostFor((string) $tenant->slug)
                .' with your email: your website, contacts and history are as you left them.'
                .($ends !== null ? ' Choose your plan by '.$ends->format('F j').' to keep the enquiries from your website.' : '')));
        });
    }

    /** When the agent last came back, if they did (SeatGrace counts their grace period from it). */
    public static function rejoinedAt(int $tenantId, int $userId): ?CarbonImmutable
    {
        $at = DB::connection(Connections::cell())->table('billing_seat_rejoins')->where('tenant_id', $tenantId)->where('user_id', $userId)->value('rejoined_at');

        return $at !== null ? CarbonImmutable::parse((string) $at) : null;
    }

    /** @param  \Closure(): void  $work */
    private function inTenant(int $tenantId, \Closure $work): void
    {
        $tenant = Tenant::query()->find($tenantId);
        if ($tenant !== null) {
            $this->tenants->runAs($tenant, $work);
        }
    }
}
