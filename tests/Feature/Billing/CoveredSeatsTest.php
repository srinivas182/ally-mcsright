<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Billing\Catalogue;
use Modules\Billing\CoveredSeats;
use Modules\Billing\Entitlements;
use Modules\Billing\Gateway\FakeGateway;
use Modules\Billing\Gateway\PaymentGateway;
use Modules\Billing\Models\AgentSubscription;
use Modules\Billing\Models\Package;
use Modules\Billing\Pricing;
use Modules\Core\Identity\Events\UserActivated;
use Modules\Core\Identity\Models\Invitation;

/* B4 (broker feedback, 4 Dec): the agent seats the brokerage's package covers, given by the broker at any level. */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 10:00'));
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create();
    $catalogue = app(Catalogue::class);
    $catalogue->saveTiers([['min_paying_agents' => 1, 'percent' => '20']]);
    $this->basic = $catalogue->savePlan(null, ['key' => 'basic', 'name' => 'Basic', 'list_cents' => 5_800, 'floor_cents' => 3_800, 'features' => ['backoffice.basic']]);
    $this->allIn = $catalogue->savePlan(null, ['key' => 'all_in', 'name' => 'All-in', 'list_cents' => 19_800, 'floor_cents' => 15_800, 'features' => ['backoffice.basic', 'crm.ai']]);
    $package = Package::query()->create(['name' => 'Brokerage', 'monthly_cents' => 49_900, 'yearly_cents' => 499_000, 'ailly_conversations' => 500, 'features' => [], 'active' => true]);
    $package->forceFill(['seats' => 2])->save();
    $this->tenant->forceFill(['billing_package_id' => $package->id])->save();
    $this->agents = collect(['Ann', 'Bob', 'Cy'])->map(fn (string $n) => User::factory()->create(['first_name' => $n]));
});

it('covers seats at any level for the agents the broker chooses, up to the package\'s number, and they pay nothing', function (): void {
    $this->actingAs($this->owner)->post('/settings/covered-seats', ['agent' => $this->agents[0]->ulid, 'plan' => $this->allIn->ulid])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post('/settings/covered-seats', ['agent' => $this->agents[1]->ulid, 'plan' => $this->basic->ulid])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post('/settings/covered-seats', ['agent' => $this->agents[2]->ulid, 'plan' => $this->basic->ulid])
        ->assertSessionHasErrors(['agent' => 'All 2 covered seats are in use. This agent pays for their own seat, or take a covered seat back from another agent first.']);

    $ann = AgentSubscription::query()->where('user_id', $this->agents[0]->id)->sole();
    expect($ann->covered)->toBeTrue()->and($ann->price_cents)->toBe(0)
        ->and(app(Entitlements::class)->activePlan($this->agents[0])?->key)->toBe('all_in')
        ->and(app(Pricing::class)->payingAgents())->toBe(0); // covered seats are not paying agents (no share on them)

    $this->actingAs($this->owner)->get('/settings/agent-plans')->assertInertia(fn (Assert $p) => $p->where('covered.total', 2)->where('covered.used', 2)->where('covered.left', 0)
        ->where('covered.agents', fn ($a): bool => count($a) === 2));

    // Taking one back frees it for Cy; Bob then chooses and pays like any other agent.
    $this->actingAs($this->owner)->delete('/settings/covered-seats/'.$this->agents[1]->ulid)->assertRedirect();
    expect(AgentSubscription::query()->where('user_id', $this->agents[1]->id)->value('status'))->toBe('ended');
    $this->actingAs($this->owner)->post('/settings/covered-seats', ['agent' => $this->agents[2]->ulid, 'plan' => $this->basic->ulid])->assertSessionHasNoErrors();

    // Only the owner gives seats.
    $this->actingAs($this->agents[0])->post('/settings/covered-seats', ['agent' => $this->agents[1]->ulid, 'plan' => $this->basic->ulid])->assertForbidden();
});

it('gives a covered seat chosen in an invitation when it is accepted, and holds it meanwhile', function (): void {
    $this->actingAs($this->owner)->get('/users')->assertInertia(fn (Assert $p) => $p->where('seats.total', 2)->where('seats.left', 2));
    $this->actingAs($this->owner)->post('/users/invitations', ['email' => 'dee@acme.test', 'first_name' => 'Dee', 'last_name' => 'Lane', 'kind' => 'agent', 'seat' => $this->allIn->ulid])
        ->assertSessionHasNoErrors();
    expect(app(CoveredSeats::class)->left())->toBe(1); // held for the invitation
    $this->actingAs($this->owner)->post('/users/invitations', ['email' => 'eve@acme.test', 'first_name' => 'Eve', 'last_name' => 'Lane', 'kind' => 'agent', 'seat' => $this->basic->ulid]);
    $this->actingAs($this->owner)->post('/users/invitations', ['email' => 'fay@acme.test', 'first_name' => 'Fay', 'last_name' => 'Lane', 'kind' => 'agent', 'seat' => $this->basic->ulid])
        ->assertSessionHasErrors('seat');

    // Dee accepts: her seat is covered at All-in.
    Invitation::query()->where('email', 'dee@acme.test')->update(['accepted_at' => now()]);
    $dee = User::factory()->create(['first_name' => 'Dee', 'email' => 'dee@acme.test']);
    UserActivated::dispatch($this->tenant->id, $dee->id, $this->owner->id);
    $sub = AgentSubscription::query()->where('user_id', $dee->id)->sole();
    expect($sub->covered)->toBeTrue()->and($sub->agent_plan_id)->toBe($this->allIn->id)->and(app(CoveredSeats::class)->left())->toBe(0);
});

it('covers an agent who pays now and stops their own card payments after the month they paid for (QA 16 Dec B025)', function (): void {
    app()->instance(PaymentGateway::class, $gateway = new FakeGateway);
    AgentSubscription::query()->create(['user_id' => $this->agents[0]->id, 'agent_plan_id' => $this->basic->id, 'status' => 'active', 'price_cents' => 5_800,
        'subsidy_cents' => 0, 'sponsored' => false, 'gateway_ref' => 'sub_ann', 'customer_ref' => 'cus_ann', 'current_period_end' => now()->addDays(10)]);
    $this->actingAs($this->owner)->post('/settings/covered-seats', ['agent' => $this->agents[0]->ulid, 'plan' => $this->allIn->ulid])->assertSessionHasNoErrors();
    expect($gateway->cancelled)->toBe(['sub_ann'])
        ->and(AgentSubscription::query()->where('user_id', $this->agents[0]->id)->where('status', 'active')->sole()->covered)->toBeTrue();
});
