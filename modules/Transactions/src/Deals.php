<?php

declare(strict_types=1);

namespace Modules\Transactions;

use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Compensation\Calculator\AgentShare;
use Modules\Compensation\Calculator\DealSideInput;
use Modules\Compensation\CommissionService;
use Modules\Compensation\Enums\DealClass;
use Modules\Compensation\Enums\Side;
use Modules\Compensation\Exceptions\NoPlanForAgent;
use Modules\Compensation\Models\Calculation;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\CustomFields\CustomFields;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Support\Connections;
use Modules\Crm\Models\Contact;
use Modules\Ledger\Money\Money;
use Modules\Transactions\Events\DealStatusChanged;
use Modules\Transactions\Models\Deal;
use Modules\Transactions\Models\Item;

/**
 * Deals and their lifecycle (specs/transactions/01): pre-contract → under contract (commission
 * calculated) → closed (only when every required document is approved or waived; commission and
 * revenue share finalised; file locked) or fell through (with a reason).
 */
final class Deals
{
    public const TYPES = ['listing', 'buyer', 'dual', 'lease', 'referral', 'new_construction'];

    public function __construct(private readonly Checklists $checklists, private readonly CommissionService $commissions, private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data  type, street, city, state_code, postal_code, mls_number, price_cents; buyer_agent_user_id (dual)
     */
    public function create(array $data, User $agent, User $by, ?Contact $contact = null): Deal
    {
        if (! in_array($data['type'] ?? null, self::TYPES, true)) {
            throw ValidationException::withMessages(['type' => 'Choose the kind of deal.']);
        }

        return DB::connection(Connections::cell())->transaction(function () use ($data, $agent, $by, $contact): Deal {
            $deal = Deal::query()->create([
                'type' => $data['type'], 'status' => 'pre_contract', 'agent_user_id' => $agent->id, 'contact_id' => $contact?->id,
                'street' => (string) $data['street'], 'city' => $data['city'] ?? null, 'state_code' => strtoupper((string) $data['state_code']),
                'postal_code' => $data['postal_code'] ?? null, 'mls_number' => $data['mls_number'] ?? null, 'price_cents' => (int) ($data['price_cents'] ?? 0),
                'created_by' => $by->id,
            ]);
            if ($contact !== null) {
                // One record from CRM to close: the client is a party, nothing typed twice.
                DB::connection(Connections::cell())->table('tx_parties')->insert([
                    'tenant_id' => $deal->tenant_id, 'deal_id' => $deal->id, 'role' => $deal->type === 'listing' ? 'seller' : 'buyer',
                    'name' => trim($contact->first_name.' '.$contact->last_name), 'email' => $contact->primary_email, 'phone' => $contact->primary_phone,
                    'contact_id' => $contact->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $this->checklists->apply($deal);
            $this->audit->record('transactions.deal.created', $deal, metadata: ['type' => $deal->type, 'address' => $deal->street], label: $deal->street);
            DealStatusChanged::dispatch($deal->tenant_id, $deal->id, null, 'pre_contract');
            if ($deal->type === 'dual') {
                $this->pairBuyerSide($deal, User::query()->find((int) ($data['buyer_agent_user_id'] ?? 0)) ?? $agent, $by);
            }

            return $deal;
        });
    }

    /**
     * @param  array<string, mixed>  $data  price_cents, gci_cents, contract_date, closing_date (under contract); buyer_gci_cents (dual); reason (fell through)
     */
    public function moveTo(Deal $deal, string $status, User $by, array $data = []): Deal
    {
        if (DualAgency::isBuyerSide($deal) && ! $this->movingPair) {
            throw ValidationException::withMessages(['status' => 'This is the buyer side of a dual deal. Change its status on the dual deal: '.(DualAgency::other($deal)->street ?? 'the seller side').'.']);
        }
        $buyerSide = $deal->type === 'dual' ? DualAgency::other($deal) : null;
        if ($buyerSide !== null && $status === 'under_contract' && (int) ($data['buyer_gci_cents'] ?? 0) <= 0) {
            throw ValidationException::withMessages(['status' => 'For a dual deal, give both commissions: the seller side and the buyer side.']);
        }

        return DB::connection(Connections::cell())->transaction(function () use ($deal, $status, $by, $data, $buyerSide): Deal {
            $this->moveOne($deal, $status, $by, $data);
            if ($buyerSide !== null && in_array($buyerSide->status, ['pre_contract', 'under_contract'], true)) {
                // DA1: the buyer side moves with the dual deal, on its own commission.
                $this->movingPair = true;
                try {
                    $this->moveOne($buyerSide, $status, $by, ['gci_cents' => (int) ($data['buyer_gci_cents'] ?? 0)] + $data);
                } finally {
                    $this->movingPair = false;
                }
            }

            return $deal->refresh();
        });
    }

    /** DA1: true while the buyer side of a dual deal is being moved with it. */
    private bool $movingPair = false;

    /**
     * @param  array<string, mixed>  $data
     */
    private function moveOne(Deal $deal, string $status, User $by, array $data): void
    {
        $from = $deal->status;
        if ($deal->locked_at !== null) {
            throw ValidationException::withMessages(['status' => 'This deal is closed and locked.']);
        }

        match ($status) {
            'under_contract' => $this->underContract($deal, $data),
            'closed' => $this->close($deal, $by, isset($data['closed_on']) ? CarbonImmutable::parse((string) $data['closed_on']) : null),
            'fell_through' => $this->fellThrough($deal, (string) ($data['reason'] ?? '')),
            default => throw ValidationException::withMessages(['status' => 'Unknown status.']),
        };
        $this->audit->record('transactions.deal.status', $deal, changes: ['status' => ['old' => $from, 'new' => $status]], severity: $status === 'closed' ? 'notice' : 'info', label: $deal->street);
        app(Compliance\ComplianceScan::class)->run($deal);
        DealStatusChanged::dispatch($deal->tenant_id, $deal->id, $from, $status);
    }

    /** DA1: the buyer side of a new dual deal: same home, its own agent and commission, no checklist of its own. */
    private function pairBuyerSide(Deal $dual, User $agent, User $by): void
    {
        $buyer = Deal::query()->create(['type' => 'buyer', 'status' => 'pre_contract', 'agent_user_id' => $agent->id, 'street' => $dual->street, 'city' => $dual->city,
            'state_code' => $dual->state_code, 'postal_code' => $dual->postal_code, 'mls_number' => $dual->mls_number, 'price_cents' => $dual->price_cents,
            'created_by' => $by->id, 'paired_deal_id' => $dual->id]);
        $dual->update(['paired_deal_id' => $buyer->id]);
        $this->audit->record('transactions.deal.dual_paired', $dual, metadata: ['buyer_side' => $buyer->ulid, 'buyer_agent' => $agent->id], label: $dual->street);
        DealStatusChanged::dispatch($buyer->tenant_id, $buyer->id, null, 'pre_contract');
    }

    /**
     * How many things each deal still needs, for a list of deals, in a few queries (PS1: the deals list did three
     * queries per deal).
     *
     * @param  list<int>  $dealIds
     * @return array<int, int>
     */
    public function missingCounts(array $dealIds): array
    {
        $items = Item::query()->whereIn('deal_id', $dealIds)->where('required', true)->whereNotIn('status', ['approved', 'waived'])
            ->groupBy('deal_id')->selectRaw('deal_id, count(*) as n')->pluck('n', 'deal_id');
        $fields = app(CustomFields::class)->missingToCloseCounts($dealIds);
        $out = [];
        foreach ($dealIds as $id) {
            $out[$id] = (int) ($items[$id] ?? 0) + (int) ($fields[$id] ?? 0);
        }

        return $out;
    }

    /**
     * Required checklist items that are not approved or waived yet.
     *
     * @return list<array{label: string, status: string}>
     */
    public function missing(Deal $deal): array
    {
        $items = Item::query()->where('deal_id', $deal->id)->where('required', true)->whereNotIn('status', ['approved', 'waived'])->orderBy('sort')
            ->get()->map(fn (Item $i): array => ['label' => $i->label, 'status' => $i->status])->all();
        // Custom fields the brokerage requires before closing (specs/core/10, N1).
        foreach (app(CustomFields::class)->missingToClose($deal->id) as $label) {
            $items[] = ['label' => $label, 'status' => 'field_missing'];
        }

        return array_values($items);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function underContract(Deal $deal, array $data): void
    {
        $price = (int) ($data['price_cents'] ?? $deal->price_cents);
        $gci = (int) ($data['gci_cents'] ?? 0);
        if ($deal->status !== 'pre_contract' || $price <= 0 || $gci <= 0 || empty($data['contract_date']) || empty($data['closing_date'])) {
            throw ValidationException::withMessages(['status' => 'To go under contract, give the price, the commission (GCI), the contract date and the expected closing date.']);
        }
        foreach (app()->tagged('transactions.deal_guards') as $guard) {
            if ($guard instanceof DealGuard && ($reason = $guard->check($deal)) !== null) {
                throw ValidationException::withMessages(['status' => $reason]);
            }
        }
        $closing = CarbonImmutable::parse((string) $data['closing_date']);
        $calc = $this->calculate($deal, fn () => $this->commissions->calculate($this->input($deal, $gci, $price, $closing), $deal->ulid));
        $deal->update(['status' => 'under_contract', 'price_cents' => $price, 'gci_cents' => $gci, 'contract_date' => $data['contract_date'],
            'closing_date' => $closing->toDateString(), 'calculation_id' => $calc->id]);
        app(Timeline\Timeline::class)->refresh($deal); // the timeline from the contract date (specs/ai/02, §8)
    }

    private function close(Deal $deal, User $by, ?CarbonImmutable $on = null): void
    {
        // QA2: the broker confirms the day it closed (today unless they say otherwise; never in the future).
        $on = $on === null || $on->isFuture() ? CarbonImmutable::today() : $on->startOfDay();
        if ($deal->status !== 'under_contract') {
            throw ValidationException::withMessages(['status' => 'Only a deal under contract can close.']);
        }
        $missing = $this->missing($deal);
        if ($missing !== []) {
            throw ValidationException::withMessages(['status' => 'Before closing, these still need approval: '.implode(', ', array_column($missing, 'label')).'.']);
        }
        // QA 19 Dec (Usha 13): closing locks the deal for good, so a file with an open blocker (a missing signature, an
        // unlicensed agent, a wire problem…) cannot close until the blocker is fixed or dismissed with a reason.
        rescue(fn () => app(Compliance\ComplianceScan::class)->run($deal), null, true); // today's findings, not stale ones
        $blockers = DB::connection(Connections::cell())->table('tx_findings')->where('deal_id', $deal->id)->where('status', 'open')->where('severity', 'blocker')
            ->where('code', 'not like', 'risk.%')->where('code', 'not like', 'agent.%') // the file itself, not timing or the roster
            ->orderBy('id')->limit(3)->pluck('message')->all();
        if ($blockers !== []) {
            throw ValidationException::withMessages(['status' => 'This file still has '.(count($blockers) === 1 ? 'a blocker' : 'blockers').' to fix before it can close: '
                .implode(' ', array_map(fn (string $m): string => rtrim($m, '.').'.', $blockers)).' Fix it on the Documents tab, or dismiss it there with a reason.']);
        }
        // Recalculate on the actual closing date, then finalise (commission, caps and revenue share).
        $pending = $this->calculate($deal, fn () => $this->commissions->calculate($this->input($deal, $deal->gci_cents, $deal->price_cents, $on), $deal->ulid));
        $final = $this->commissions->finalise($pending, $by->id);
        $deal->update(['status' => 'closed', 'closed_on' => $on->toDateString(), 'calculation_id' => $final->id, 'locked_at' => now()]);
    }

    private function fellThrough(Deal $deal, string $reason): void
    {
        if (! in_array($deal->status, ['pre_contract', 'under_contract'], true) || mb_strlen(trim($reason)) < 5) {
            throw ValidationException::withMessages(['reason' => 'Say why the deal fell through.']);
        }
        $deal->update(['status' => 'fell_through', 'cancel_reason' => trim($reason)]);
    }

    /**
     * Story 12: an agent is leaving, so the brokerage hands an open deal to another agent. The new agent takes the
     * old agent's place (and share, where the deal is split), and the commission is worked out again for them.
     */
    public function handOver(Deal $deal, User $to, User $by): void
    {
        if (! in_array($deal->status, ['pre_contract', 'under_contract'], true) || $deal->locked_at !== null) {
            throw ValidationException::withMessages(['to' => 'Only an open deal can be handed to another agent.']);
        }
        if ($to->tenant_id !== $deal->tenant_id || ! $to->isActive() || ! $to->isKind(UserKind::Agent, UserKind::Owner)) {
            throw ValidationException::withMessages(['to' => 'Choose an active agent in this brokerage.']);
        }
        $from = (int) $deal->agent_user_id;
        if ($from === $to->id) {
            return;
        }
        $db = DB::connection(Connections::cell());
        $db->transaction(function () use ($db, $deal, $from, $to): void {
            $old = $db->table('tx_deal_agents')->where('deal_id', $deal->id)->where('user_id', $from)->first();
            $mine = $db->table('tx_deal_agents')->where('deal_id', $deal->id)->where('user_id', $to->id)->first();
            if ($old !== null && $mine !== null) { // the new agent was already on the deal: their shares join up
                $db->table('tx_deal_agents')->where('id', $mine->id)->update(['share_percent' => (string) BigDecimal::of((string) $mine->share_percent)
                    ->plus(BigDecimal::of((string) $old->share_percent))->toScale(4, RoundingMode::HalfUp), 'updated_at' => now()]);
                $db->table('tx_deal_agents')->where('id', $old->id)->delete();
                if ($db->table('tx_deal_agents')->where('deal_id', $deal->id)->count() === 1) {
                    $db->table('tx_deal_agents')->where('deal_id', $deal->id)->delete(); // one agent with 100% needs no split rows
                }
            } elseif ($old !== null) {
                $db->table('tx_deal_agents')->where('id', $old->id)->update(['user_id' => $to->id, 'updated_at' => now()]);
            }
            $deal->update(['agent_user_id' => $to->id]);
        });
        $this->audit->record('transactions.deal.handed_over', $deal, metadata: ['from' => $from, 'to' => $to->id], severity: 'notice', label: $deal->street);
        if ($deal->status === 'under_contract' && $deal->gci_cents > 0 && $deal->closing_date !== null) {
            $calc = $this->calculate($deal, fn () => $this->commissions->calculate($this->input($deal, $deal->gci_cents, $deal->price_cents,
                CarbonImmutable::parse($deal->closing_date->toDateString())), $deal->ulid, $by->id, 'Handed to another agent'));
            $deal->update(['calculation_id' => $calc->id]);
        }
    }

    /**
     * CM5: the agents on a deal and their share of the commission (the deal's agent with 100% when none are set).
     *
     * @return list<array{user_id: int, share_percent: string}>
     */
    public function agents(Deal $deal): array
    {
        $rows = DB::connection(Connections::cell())->table('tx_deal_agents')->where('deal_id', $deal->id)->orderBy('id')->get(['user_id', 'share_percent']);

        return $rows->isEmpty() ? [['user_id' => $deal->agent_user_id, 'share_percent' => '100']]
            : array_values($rows->map(fn (object $r): array => ['user_id' => (int) $r->user_id, 'share_percent' => rtrim(rtrim((string) BigDecimal::of((string) $r->share_percent)->toScale(4), '0'), '.')])->all());
    }

    /**
     * CM5: sets who is on the deal and their share (they must add up to 100%; the deal's agent stays on it). Before
     * closing only; a deal under contract is recalculated straight away.
     *
     * @param  list<array{user: string, share: string|float|int}>  $agents  user ulid and percent
     */
    public function setAgents(Deal $deal, array $agents, User $by): void
    {
        if (! in_array($deal->status, ['pre_contract', 'under_contract'], true) || $deal->locked_at !== null) {
            throw ValidationException::withMessages(['agents' => 'The agents can only change before the deal closes.']);
        }
        $rows = [];
        $total = BigDecimal::zero();
        foreach ($agents as $i => $a) {
            $user = User::query()->where('ulid', $a['user'])->whereIn('kind', [UserKind::Agent, UserKind::Owner])->where('status', 'active')->first();
            $share = (string) $a['share'];
            if (! $user instanceof User) {
                throw ValidationException::withMessages(["agents.{$i}.user" => 'Choose an active agent.']);
            }
            if (! is_numeric($share) || BigDecimal::of($share)->isLessThanOrEqualTo(0) || BigDecimal::of($share)->isGreaterThan(100)) {
                throw ValidationException::withMessages(["agents.{$i}.share" => 'Give each agent a share above 0 and up to 100%.']);
            }
            if (isset($rows[$user->id])) {
                throw ValidationException::withMessages(["agents.{$i}.user" => "{$user->name} is on the list twice."]);
            }
            $rows[$user->id] = (string) BigDecimal::of($share)->toScale(4, RoundingMode::HalfUp);
            $total = $total->plus(BigDecimal::of($share));
        }
        if (! isset($rows[$deal->agent_user_id])) {
            throw ValidationException::withMessages(['agents' => 'The deal\'s agent must stay on the deal.']);
        }
        if ($total->minus(100)->abs()->isGreaterThan(BigDecimal::of('0.01'))) {
            throw ValidationException::withMessages(['agents' => "The shares must add up to 100%, not {$total}%."]);
        }
        $db = DB::connection(Connections::cell());
        $db->transaction(function () use ($db, $deal, $rows, $by): void {
            $db->table('tx_deal_agents')->where('deal_id', $deal->id)->delete();
            if (count($rows) > 1) {
                foreach ($rows as $userId => $share) {
                    $db->table('tx_deal_agents')->insert(['tenant_id' => $deal->tenant_id, 'deal_id' => $deal->id, 'user_id' => $userId, 'share_percent' => $share,
                        'set_by' => $by->id, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        });
        $this->audit->record('transactions.deal.agents', $deal, metadata: ['agents' => array_map(fn ($id, $s) => ['user_id' => $id, 'share' => $s], array_keys($rows), $rows)],
            severity: 'notice', label: $deal->street);
        if ($deal->status === 'under_contract' && $deal->gci_cents > 0 && $deal->closing_date !== null) {
            $calc = $this->calculate($deal, fn () => $this->commissions->calculate($this->input($deal, $deal->gci_cents, $deal->price_cents,
                CarbonImmutable::parse($deal->closing_date->toDateString())), $deal->ulid, $by->id, 'Agents on the deal changed'));
            $deal->update(['calculation_id' => $calc->id]);
        }
    }

    /**
     * The commission calculation, with a plain message when an agent on the deal has no commission plan and the
     * brokerage has no default plan (or the plan has no version in force yet), instead of an error page.
     *
     * @param  callable(): Calculation  $run
     */
    private function calculate(Deal $deal, callable $run): Calculation
    {
        try {
            return $run();
        } catch (NoPlanForAgent $e) {
            $names = User::query()->whereIn('id', array_column($this->agents($deal), 'user_id'))->get()->map(fn (User $u): string => $u->name)->implode(', ');
            throw ValidationException::withMessages(['status' => str_contains($e->getMessage(), 'no published version')
                ? 'The commission plan for '.$names.' has no version in force on this date yet. Publish it in Commissions › Commission plans, then try again.'
                : 'There is no commission plan for '.$names.' and the brokerage has no default plan, so the commission cannot be worked out. '
                    .'Choose a default plan, or give the agent a plan, in Commissions › Commission plans, then try again.']);
        }
    }

    /**
     * @return list<AgentShare>
     */
    private function agentShares(Deal $deal): array
    {
        return array_map(fn (array $a): AgentShare => new AgentShare($a['user_id'], $a['share_percent']), $this->agents($deal));
    }

    /** The commission engine's input for a deal, with the broker's overrides for it (specs/connect/12). */
    public function input(Deal $deal, int $gci, int $price, CarbonImmutable $closing): DealSideInput
    {
        $o = $deal->pay_overrides ?? [];

        return new DealSideInput(Money::of($gci), $price, $closing, $this->agentShares($deal),
            $deal->type === 'buyer' ? Side::Buying : Side::Listing,
            match ($deal->type) {
                'lease' => DealClass::Lease, 'referral' => DealClass::ReferralOnly, 'new_construction' => DealClass::NewConstruction, default => DealClass::Sale,
            },
            // Outgoing referral fees come off the top (referrals in and out, specs/transactions/01).
            outsideReferralPercent: app(Referrals::class)->outPercent($deal),
            excludedReason: ($o['no_cap'] ?? false) === true ? (string) ($o['reason'] ?? 'Broker override') : null,
            agentSplitPercent: isset($o['agent_split_percent']) && is_scalar($o['agent_split_percent']) ? (string) $o['agent_split_percent'] : null,
            waiveFees: ($o['waive_fees'] ?? false) === true, noRevenueShare: ($o['no_revenue_share'] ?? false) === true,
            overrideReason: isset($o['reason']) && is_string($o['reason']) ? $o['reason'] : null);
    }
}
