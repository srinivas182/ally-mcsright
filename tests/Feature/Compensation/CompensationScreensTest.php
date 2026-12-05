<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Compensation\Actions\ManagePlans;
use Modules\Compensation\Calculator\AgentShare;
use Modules\Compensation\Calculator\DealSideInput;
use Modules\Compensation\CommissionService;
use Modules\Compensation\Enums\PlanType;
use Modules\Compensation\Insights;
use Modules\Compensation\Models\Calculation;
use Modules\Compensation\Models\Plan;
use Modules\Compensation\Rules\CommissionRules;
use Modules\Ledger\Money\Money;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-06-01'));
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create();
    $this->agent = User::factory()->create(['first_name' => 'Pat', 'created_at' => '2024-03-15']);
    $plans = app(ManagePlans::class);
    $plan = $plans->create(PlanType::Commission, '80/20 capped', [
        'split' => ['mode' => 'percentage', 'agent_percent' => '80'], 'cap' => ['amount_cents' => 1_600_000],
    ]);
    $plans->publish($plan->versions()->sole(), CarbonImmutable::parse('2026-01-01'));
    $plans->setDefault($plan->fresh());
    $this->service = app(CommissionService::class);
});

function closed(int $gci, string $date, int $agentId): Calculation
{
    $svc = app(CommissionService::class);

    return $svc->finalise($svc->calculate(new DealSideInput(Money::of($gci), 40_000_000, CarbonImmutable::parse($date), [new AgentShare($agentId)]), 'D'.uniqid()));
}

it('builds a plan end to end: draft, publish, default, and moving an agent onto it', function (): void {
    $this->actingAs($this->owner)->post('/compensation/plans', ['name' => 'Bad', 'type' => 'commission', 'rules' => ['split' => ['mode' => 'percentage', 'agent_percent' => '180']]])
        ->assertSessionHasErrors('split.agent_percent');

    $this->actingAs($this->owner)->post('/compensation/plans', ['name' => '90/10 no cap', 'type' => 'commission', 'rules' => ['split' => ['mode' => 'percentage', 'agent_percent' => '90']]])->assertSessionHasNoErrors();
    $plan = Plan::query()->where('name', '90/10 no cap')->sole();
    $this->actingAs($this->owner)->put("/compensation/plans/{$plan->ulid}/draft", ['rules' => ['split' => ['mode' => 'percentage', 'agent_percent' => '85']]])->assertSessionHasNoErrors();
    $draft = $plan->versions()->where('status', 'draft')->sole();
    $this->actingAs($this->owner)->post("/compensation/versions/{$draft->ulid}/publish", ['effective_from' => '2026-06-01'])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post('/compensation/assignments', ['agent' => $this->agent->ulid, 'plan' => $plan->ulid, 'from' => '2026-06-01'])->assertSessionHasNoErrors();

    $this->actingAs($this->owner)->get('/compensation/plans')->assertInertia(fn (Assert $page) => $page
        ->component('compensation/plans')->where('canManage', true)
        ->where('agents', fn ($agents) => collect($agents)->firstWhere('name', $this->agent->name)['plan'] === '90/10 no cap'));
    $this->actingAs($this->agent)->get('/compensation/plans')->assertForbidden();
    $this->actingAs($this->agent)->post('/compensation/plans', ['name' => 'x', 'type' => 'commission', 'rules' => ['split' => ['mode' => 'percentage', 'agent_percent' => '99']]])->assertForbidden();
});

it('publishes fee versions and gives credits from the screens', function (): void {
    $this->actingAs($this->owner)->post('/compensation/fees', ['code' => 'tech_fee', 'name' => 'Technology fee', 'effective_from' => '2026-01-01', 'stage' => 'post',
        'calc' => 'flat', 'amount' => '395', 'charged_to' => 'agent', 'payable_to' => 'brokerage', 'counts_toward_cap' => true, 'revenue_share_eligible' => true])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->get('/compensation/fees')->assertInertia(fn (Assert $page) => $page
        ->where('fees.0.code', 'tech_fee')->where('fees.0.versions.0.amount', '39500'));

    $this->actingAs($this->owner)->post('/compensation/credits', ['agent' => $this->agent->ulid, 'kind' => 'marketing', 'name' => 'Welcome credit', 'amount' => '250'])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->get('/compensation/credits')->assertInertia(fn (Assert $page) => $page->where('credits.0.remaining_cents', 25_000));
    $this->actingAs($this->agent)->get('/compensation/credits')->assertForbidden();
});

it('simulates a deal with the agent\'s real cap progress without saving anything', function (): void {
    closed(7_500_000, '2026-04-01', $this->agent->id); // $15,000 company dollar of a $16,000 cap
    $before = Calculation::query()->count();

    $this->actingAs($this->owner)->postJson('/compensation/simulate', [
        'gci' => '10000', 'sale_price' => '400000', 'closing_date' => '2026-06-10', 'side' => 'listing', 'deal_class' => 'sale',
        'agents' => [['ulid' => $this->agent->ulid, 'share' => '100']],
    ])->assertOk()
        ->assertJsonPath('agents.0.company_cents', 100_000)   // only $1,000 left before the cap
        ->assertJsonPath('agents.0.agent_net_cents', 900_000)
        ->assertJsonPath('agents.0.capped', true);
    expect(Calculation::query()->count())->toBe($before);
});

it('counts the post-cap fee in the brokerage\'s part and names people in the calculator (QA: Lakshmi B045, B018)', function (): void {
    $plans = app(ManagePlans::class);
    $plan = $plans->create(PlanType::Commission, '90/10 capped with fee', [
        'split' => ['mode' => 'percentage', 'agent_percent' => '90'], 'cap' => ['amount_cents' => 100_000], 'post_cap' => ['fee' => ['calc' => 'flat', 'amount' => 50_000]],
    ]);
    $plans->publish($plan->versions()->sole(), CarbonImmutable::parse('2026-01-01'));
    $plans->setDefault($plan->fresh());
    closed(2_000_000, '2026-04-01', $this->agent->id); // capped already

    $r = $this->actingAs($this->owner)->postJson('/compensation/simulate', [
        'gci' => '10000', 'sale_price' => '400000', 'closing_date' => '2026-06-10', 'side' => 'buying', 'deal_class' => 'sale',
        'agents' => [['ulid' => $this->agent->ulid, 'share' => '100']],
    ])->assertOk()->assertJsonPath('agents.0.post_cap_fee_cents', 50_000)->assertJsonPath('agents.0.capped', true);
    // Everything adds up to the commission: the agent's take-home and the brokerage's part (with the fee).
    expect($r->json('agents.0.agent_net_cents') + $r->json('agents.0.company_cents'))->toBe(1_000_000)
        ->and($r->json('company_cents'))->toBe($r->json('agents.0.company_cents'))
        ->and($r->json('brokerage_keeps_cents'))->toBe($r->json('company_cents') - $r->json('revenue_share_cents'))
        ->and(collect($r->json('steps'))->contains(fn (string $s): bool => str_starts_with($s, $this->agent->name.' (')))->toBeTrue();

    $this->actingAs($this->owner)->get('/compensation/simulator')->assertInertia(fn (Assert $page) => $page
        ->where('dealClasses', fn ($c) => collect($c)->firstWhere('value', 'bpo')['label'] === 'BPO (broker price opinion)'));
});

it('shows each agent their plan: cap progress, forecast and pending take-home', function (): void {
    closed(2_500_000, '2026-04-15', $this->agent->id); // $5,000 company dollar since 15 March
    $this->service->calculate(new DealSideInput(Money::of(1_000_000), 40_000_000, CarbonImmutable::parse('2026-06-20'), [new AgentShare($this->agent->id)]), 'P1');

    $this->actingAs($this->agent)->get('/my-plan')->assertInertia(fn (Assert $page) => $page
        ->component('compensation/my-plan')->where('me.plan', '80/20 capped')->where('me.paid_cents', 500_000)->where('me.to_cap_cents', 1_100_000)
        ->where('me.pending_deals', 1)->where('me.pending_take_home_cents', 800_000)
        // QA (Lakshmi B054): the pace in deals, the plan in plain words.
        ->where('me.forecast', fn ($f) => str_starts_with((string) $f, '$11,000 to go: about 3 more deals like your recent ones.'))
        ->where('me.terms', fn ($t) => collect($t)->contains('You keep 80% of each commission; the brokerage keeps 20%.')
            && collect($t)->contains(fn (string $l): bool => str_starts_with($l, 'Once you have paid the brokerage $16,000 in your cap year, you keep 100%')))
        // CP1: this year's take-home: closed, under contract, and the rest of the year at the last 12 months' pace.
        ->where('me.year.closed_cents', 2_000_000)->where('me.year.pending_cents', 800_000)->where('me.year.months_left', 6)
        ->where('me.year.projected_cents', 1_000_000)->where('me.year.total_cents', 3_800_000));

    closed(10_000_000, '2026-05-01', $this->agent->id);
    $this->actingAs($this->agent)->get('/my-plan')->assertInertia(fn (Assert $page) => $page->where('me.capped', true));
});

it('reports company dollar by plan and agent, and replays the last year through a proposed plan', function (): void {
    closed(5_000_000, '2026-02-01', $this->agent->id);
    closed(5_000_000, '2026-03-01', $this->agent->id);

    $this->actingAs($this->owner)->get('/compensation/profitability?year=2026')->assertInertia(fn (Assert $page) => $page
        ->where('report.totals.deals', 2)->where('report.totals.company_cents', 1_600_000)->where('report.plans.0.key', '80/20 capped'));

    $this->actingAs($this->owner)->postJson('/compensation/what-if', ['rules' => ['split' => ['mode' => 'percentage', 'agent_percent' => '70'], 'cap' => ['amount_cents' => 2_000_000]]])
        ->assertOk()->assertJsonPath('deals', 2)->assertJsonPath('actual_company_cents', 1_600_000)->assertJsonPath('proposed_company_cents', 2_000_000);

    $staff = User::factory()->staff()->create();
    $this->actingAs($staff)->get('/compensation/profitability')->assertForbidden();
});

it('shows agents My commission plan and owners the Compensation menu', function (): void {
    $menu = fn (User $u) => collect($this->actingAs($u)->get('/contacts')->viewData('page')['props']['navigation'])->flatMap(fn ($g) => collect($g['items'])->pluck('title'))->all();

    expect($menu($this->agent))->toContain('My commission plan')->not->toContain('Commission calculator')
        ->and($menu($this->owner))->toContain('Commission plans', 'Fees', 'Credits', 'Commission calculator', 'Profitability')->not->toContain('My commission plan');
});

it('tells a flat-fee agent the fee in plain words (QA: Lakshmi B054)', function (): void {
    expect(Insights::terms(CommissionRules::fromArray(['split' => ['mode' => 'flat_fee', 'bands' => [['up_to_price_cents' => null, 'fee_cents' => 50_000]]]])))
        ->toBe(['You pay the brokerage a flat $500 per deal and keep the rest.']);
});
