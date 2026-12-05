<?php

declare(strict_types=1);

namespace Modules\Billing;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Gateway\PaymentGateway;
use Modules\Billing\Models\AgentSubscription;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Enums\TenantStatus;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use RuntimeException;

/**
 * Reject and refund (Dec 2026): for the rare case found after payment (the license isn't theirs). HQ rejects a
 * brokerage from HQ › Sign-ups; an owner rejects an agent from Team. Either way the subscription is stopped, the
 * latest payment is refunded in full, the account is closed, the person is emailed why, and it's audited.
 */
final class Refunds
{
    public function __construct(private readonly PaymentGateway $gateway, private readonly TenantContext $tenants) {}

    /** HQ: a brokerage sign-up that has paid. Returns the cents refunded. */
    public function rejectBrokerage(string $signupUlid, string $reason, User $by): int
    {
        abort_unless($by->isKind(UserKind::HqStaff), 403);
        $db = DB::connection(Connections::control());
        $signup = $db->table('signups')->where('ulid', $signupUlid)->where('status', 'live')->first();
        if ($signup === null || $signup->tenant_id === null) {
            throw ValidationException::withMessages(['refund' => 'Only a paid sign-up can be rejected and refunded.']);
        }
        $sub = $db->table('billing_tenant_subscriptions')->where('tenant_id', $signup->tenant_id)->where('status', '!=', 'ended')->orderByDesc('id')->first();
        $refunded = $sub !== null && $sub->gateway_ref !== null && $sub->gateway_ref !== '' ? $this->stop((string) $sub->gateway_ref, 'reject-brokerage:'.$signupUlid) : 0;
        $db->table('billing_tenant_subscriptions')->where('tenant_id', $signup->tenant_id)->where('status', '!=', 'ended')->update(['status' => 'ended', 'updated_at' => now()]);
        Tenant::query()->whereKey((int) $signup->tenant_id)->update(['status' => TenantStatus::Suspended->value]);
        $db->table('signups')->where('id', $signup->id)->update(['status' => 'refused', 'error' => mb_substr('Rejected and refunded: '.$reason, 0, 500), 'updated_at' => now()]);
        Notification::route('mail', (string) $signup->owner_email)->notify(new RefundMail("About your RightAlly sign-up: {$signup->brokerage}",
            "We could not confirm that the real estate license used to sign up {$signup->brokerage} is yours. Reason: {$reason}. "
            .'We have cancelled the subscription and refunded '.self::usd($refunded).' to your card. Please contact us if you think this is a mistake.'));
        app(AuditLogger::class)->record('billing.signup.rejected_refunded', metadata: ['signup' => $signupUlid, 'refunded_cents' => $refunded, 'reason' => $reason], severity: 'warning', label: (string) $signup->brokerage);

        return $refunded;
    }

    /** An owner: an agent who paid for their seat plan. Returns the cents refunded. */
    public function rejectAgent(User $agent, string $reason, User $by): int
    {
        abort_unless($by->isKind(UserKind::Owner) && $agent->isKind(UserKind::Agent) && $agent->tenant_id === $by->tenant_id, 403);
        $sub = AgentSubscription::query()->where('user_id', $agent->id)->where('status', '!=', 'ended')->latest('id')->first();
        $paid = $sub !== null && $sub->gateway_ref !== null && $sub->gateway_ref !== '' && $sub->gateway_ref !== 'sponsored' && ! $sub->sponsored;
        $refunded = $paid ? $this->stop((string) $sub->gateway_ref, 'reject-agent:'.$agent->ulid) : 0;
        $sub?->update(['status' => 'ended']);
        $agent->forceFill(['status' => UserStatus::Deactivated])->save();
        $brokerage = $this->tenants->current()->name;
        $agent->notify(new RefundMail("About joining {$brokerage}", "{$brokerage} could not confirm that the real estate license you joined with is yours. Reason: {$reason}. "
            .($refunded > 0 ? 'Your plan is cancelled and '.self::usd($refunded).' has been refunded to your card. ' : 'Your account is closed. ')
            .'Please contact the brokerage if you think this is a mistake.'));
        $by->notify(new RefundMail("You rejected {$agent->name}", "{$agent->name}'s account is closed".($refunded > 0 ? ' and '.self::usd($refunded).' was refunded to their card' : '').". Reason: {$reason}."));
        app(AuditLogger::class)->record('billing.agent.rejected_refunded', $agent, metadata: ['refunded_cents' => $refunded, 'reason' => $reason], severity: 'warning', label: $agent->name);

        return $refunded;
    }

    private function stop(string $subscriptionRef, string $key): int
    {
        try {
            $refunded = $this->gateway->refundLatest($subscriptionRef, $key);
            $this->gateway->endUnpaid($subscriptionRef);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['refund' => 'The payment provider refused: '.$e->getMessage().' Nothing was changed here; try again or refund it in Stripe.']);
        }

        return $refunded;
    }

    private static function usd(int $cents): string
    {
        return '$'.number_format($cents / 100, 2);
    }
}
