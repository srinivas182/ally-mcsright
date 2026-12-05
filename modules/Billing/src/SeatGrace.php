<?php

declare(strict_types=1);

namespace Modules\Billing;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Modules\Billing\Models\AgentSubscription;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Core\Notices\Notices;
use Modules\Core\Tenancy\TenantContext;

/**
 * Grace period for agents without a seat (owner's decision, Dec 2026). Where agents pay for their own seat, an agent
 * with no paid or covered plan keeps their website enquiries for a grace period (14 days by default) counted from
 * the latest of: when this rule started, when they joined, when their last plan ended, and when they came back after
 * leaving. After that, their page shows what they are missing and enquiries go to the broker. They are told when the
 * grace period starts and three days before it ends.
 */
final class SeatGrace
{
    public function __construct(private readonly Entitlements $entitlements, private readonly TenantContext $tenants) {}

    public static function days(): int
    {
        return max(0, (int) config('billing.no_seat_grace_days', 14));
    }

    /** Whether the agent has a seat: the brokerage pays, they have a paid or covered plan, or they are in their grace period. */
    public function hasSeat(User $agent): bool
    {
        return $this->paidSeat($agent) || ($this->ends($agent)?->isFuture() ?? false);
    }

    public function paidSeat(User $agent): bool
    {
        return ! $agent->isKind(UserKind::Agent) || $this->entitlements->model() !== 'agent_pays' || $this->entitlements->activePlan($agent) !== null;
    }

    /** When the agent's grace period ends, or null when they have a seat. */
    public function ends(User $agent): ?CarbonImmutable
    {
        if ($this->paidSeat($agent)) {
            return null;
        }
        $start = CarbonImmutable::parse((string) config('billing.no_seat_from', '2026-12-05'));
        $joined = $agent->created_at !== null ? CarbonImmutable::parse($agent->created_at) : null;
        $ended = AgentSubscription::query()->where('user_id', $agent->id)->where('status', 'ended')->max('updated_at');
        foreach ([$joined, $ended !== null ? CarbonImmutable::parse((string) $ended) : null, AgentLeft::rejoinedAt($this->tenants->id(), $agent->id)] as $d) {
            if ($d !== null && $d->gt($start)) {
                $start = $d;
            }
        }

        return $start->addDays(self::days());
    }

    /** Daily: tells agents in their grace period when it started and again three days before it ends. Returns how many were told. */
    public function remind(): int
    {
        if ($this->entitlements->model() !== 'agent_pays') {
            return 0;
        }
        $told = 0;
        foreach (User::query()->where('kind', UserKind::Agent)->where('status', UserStatus::Active)->get() as $agent) {
            $ends = $this->ends($agent);
            if ($ends === null || $ends->isPast()) {
                continue;
            }
            $stage = $ends->diffInDays(CarbonImmutable::now()) <= 3 ? 'soon' : 'start';
            $key = 'seat-grace:'.$this->tenants->id().':'.$agent->id.':'.$ends->toDateString().':'.$stage;
            if (! Cache::add($key, true, now()->addDays(self::days() + 7))) {
                continue;
            }
            app(Notices::class)->add($agent, 'seat_grace', 'Choose a plan by '.$ends->format('F j').' to keep your website enquiries',
                'Your brokerage has agents choose their own RightAlly plan. Until you do, enquiries from your page go to your broker from '.$ends->format('F j').'.', '/plans', $stage === 'soon');
            $told++;
        }

        return $told;
    }
}
