<?php

declare(strict_types=1);

namespace Modules\Billing;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Models\AgentPlan;
use Modules\Billing\Models\AgentSubscription;
use Modules\Billing\Models\Package;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Events\UserActivated;
use Modules\Core\Identity\Models\Invitation;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;

/**
 * B4 (broker feedback, Dec 2026): the agent seats included in the brokerage's package. The broker gives them to the
 * agents they choose, at any seat level: those agents add no card and nobody is charged for them. Every other agent
 * pays for their own seat. A seat given in an invitation is held until the invitation is accepted or withdrawn; a
 * seat taken back makes that agent choose and pay for a seat like any other.
 */
final class CoveredSeats
{
    public function __construct(private readonly TenantContext $tenants, private readonly Pricing $pricing) {}

    /** How many seats the brokerage's package includes. */
    public function total(): int
    {
        $packageId = $this->tenants->check() ? $this->tenants->current()->getAttribute('billing_package_id') : null;

        return $packageId !== null ? (int) (Package::query()->whereKey((int) $packageId)->value('seats') ?? 0) : 0;
    }

    /** Seats in use: agents covered now, and invitations waiting with a covered seat. */
    public function used(): int
    {
        return AgentSubscription::query()->where('covered', true)->whereIn('status', ['active', 'grace'])->count()
            + Invitation::query()->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->get()
                ->filter(fn (Invitation $i): bool => is_string($i->extras['seat'] ?? null))->count();
    }

    public function left(): int
    {
        return max(0, $this->total() - $this->used());
    }

    /** @return array{total: int, used: int, left: int, plans: list<array{ulid: string, name: string, price_cents: int}>} */
    public function summary(): array
    {
        return ['total' => $this->total(), 'used' => $this->used(), 'left' => $this->left(),
            'plans' => array_values(AgentPlan::query()->where('active', true)->orderBy('sort')->get()->filter(fn (AgentPlan $p): bool => $this->pricing->offered($p))
                ->map(fn (AgentPlan $p): array => ['ulid' => $p->ulid, 'name' => $p->name, 'price_cents' => $this->pricing->priceFor($p)])->values()->all())];
    }

    /** Checks a seat level chosen in an invitation (Core's invite form), before the invitation is sent. */
    public function checkInvite(string $planUlid): void
    {
        if (! in_array($planUlid, array_column($this->summary()['plans'], 'ulid'), true)) {
            throw ValidationException::withMessages(['seat' => 'Choose one of the seat levels you offer.']);
        }
        if ($this->left() === 0) {
            throw ValidationException::withMessages(['seat' => $this->fullMessage()]);
        }
    }

    /** Gives an agent a covered seat (or changes its level). */
    public function cover(User $agent, AgentPlan $plan, User $by): AgentSubscription
    {
        if (! $agent->isKind(UserKind::Agent)) {
            throw ValidationException::withMessages(['agent' => 'Covered seats are for agents.']);
        }
        $current = AgentSubscription::query()->where('user_id', $agent->id)->whereIn('status', ['active', 'grace'])->orderByDesc('id')->first();
        // QA 16 Dec (Lakshmi B025): an agent who pays now moves onto the covered seat straight away; their own card
        // payments stop after the month they already paid for (AgentPayments::stopOwnPayments).
        $paying = $current !== null && ! $current->covered && ! $current->sponsored;
        if (($current === null || ! $current->covered) && $this->left() === 0) {
            throw ValidationException::withMessages(['agent' => $this->fullMessage()]);
        }
        if ($paying) {
            app(AgentPayments::class)->stopOwnPayments($agent);
        }
        AgentSubscription::query()->where('user_id', $agent->id)->where('status', '!=', 'ended')->update(['status' => 'ended']);
        $sub = AgentSubscription::query()->create(['user_id' => $agent->id, 'agent_plan_id' => $plan->id, 'status' => 'active', 'price_cents' => 0, 'subsidy_cents' => 0,
            'sponsored' => false, 'covered' => true, 'gateway_ref' => 'covered', 'current_period_end' => CarbonImmutable::now()->addYears(10)]);
        app(AuditLogger::class)->record('billing.seat.covered', $agent, metadata: ['plan' => $plan->key, 'by' => $by->id], severity: 'notice', label: $agent->name);
        app(Entitlements::class)->forget();

        return $sub;
    }

    /** Takes a covered seat back: the agent chooses and pays for a seat like any other (until then, no back office). */
    public function release(User $agent, User $by): void
    {
        $n = AgentSubscription::query()->where('user_id', $agent->id)->where('covered', true)->whereIn('status', ['active', 'grace'])->update(['status' => 'ended']);
        if ($n > 0) {
            app(AuditLogger::class)->record('billing.seat.released', $agent, metadata: ['by' => $by->id], severity: 'notice', label: $agent->name);
            app(Entitlements::class)->forget();
        }
    }

    /** An agent who accepted an invitation with a covered seat gets it (if one is still free). */
    public function onActivated(UserActivated $event): void
    {
        $tenant = Tenant::query()->find($event->tenantId);
        if ($tenant === null) {
            return;
        }
        $this->tenants->runAs($tenant, function () use ($event): void {
            $user = User::query()->find($event->userId);
            $invitation = $user instanceof User ? Invitation::query()->where('email', $user->email)->whereNotNull('accepted_at')->orderByDesc('id')->first() : null;
            $planUlid = $invitation !== null ? ($invitation->extras['seat'] ?? null) : null;
            $plan = is_string($planUlid) ? AgentPlan::query()->where('ulid', $planUlid)->first() : null;
            if (! $user instanceof User || ! $plan instanceof AgentPlan || ! $user->isKind(UserKind::Agent)) {
                return;
            }
            try {
                $by = $invitation->invited_by !== null ? User::query()->find($invitation->invited_by) : null;
                $this->cover($user, $plan, $by instanceof User ? $by : $user);
            } catch (ValidationException $e) {
                report($e); // no seat left by now: the agent chooses a seat like any other
            }
        });
    }

    private function fullMessage(): string
    {
        $total = $this->total();

        return $total === 0 ? 'Your package includes no covered seats: this agent pays for their own seat.'
            : "All {$total} covered seats are in use. This agent pays for their own seat, or take a covered seat back from another agent first.";
    }
}
