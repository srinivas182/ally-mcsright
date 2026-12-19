<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Billing\AgentPayments;
use Modules\Billing\BrokeragePayments;
use Modules\Billing\Catalogue;
use Modules\Billing\Gateway\FakeGateway;
use Modules\Billing\Gateway\PaymentGateway;
use Modules\Billing\Models\AgentSubscription;
use Modules\Billing\PaymentSettings;
use Modules\Billing\Pricing;
use Modules\Billing\RefundMail;
use Modules\Billing\SeatGrace;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Core\Tenancy\TenantContext;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-06-01 10:00'));
    config(['core.hq_host' => 'app.rightally.io']);
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create(['email' => 'boss@acme.test']);
    $this->agent = User::factory()->create();
    $this->gateway = new FakeGateway;
    app()->instance(PaymentGateway::class, $this->gateway);
    app(PaymentSettings::class)->setOptions(true, true, $this->owner);
    $this->brokerage = app(BrokeragePayments::class);
    $this->package = $this->brokerage->savePackage(null, ['name' => 'Brokerage', 'monthly_cents' => 29_900, 'yearly_cents' => 299_000, 'ailly_conversations' => 500, 'features' => ['backoffice.basic', 'crm.ai']]);
    $catalogue = app(Catalogue::class);
    $catalogue->saveTiers([['min_paying_agents' => 1, 'percent' => '20']]);
    $this->pro = $catalogue->savePlan(null, ['key' => 'pro', 'name' => 'Pro', 'list_cents' => 20_000, 'floor_cents' => 10_000, 'features' => ['backoffice.basic']]);
    app(Pricing::class)->setPrice($this->pro, 15_000, true, $this->owner);
});

function brokerageEvent(string $id, string $type, array $object, string $interval = 'year'): array
{
    return ['id' => $id, 'type' => $type, 'data' => ['object' => $object + ['metadata' => [
        'kind' => 'brokerage', 'tenant_id' => (string) test()->tenant->id, 'package_id' => (string) test()->package->id, 'interval' => $interval, 'price_cents' => '299000',
    ]]]];
}

function signed(array $event)
{
    return test()->call('POST', 'http://app.rightally.io/billing/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => 'fake-signature', 'CONTENT_TYPE' => 'application/json'], json_encode($event));
}

it('lets owners pay the brokerage fee monthly or yearly, with sales tax', function (): void {
    $this->actingAs($this->owner)->post('/settings/billing/checkout', ['package' => $this->package->ulid, 'interval' => 'year'], ['X-Inertia' => 'true'])
        ->assertHeader('X-Inertia-Location', 'https://checkout.example/session/1');
    expect($this->gateway->checkouts[0])->toMatchArray(['email' => 'boss@acme.test', 'unitCents' => 299_000, 'interval' => 'year', 'automaticTax' => true])
        ->and($this->gateway->checkouts[0]['metadata']['kind'])->toBe('brokerage');

    $this->actingAs($this->agent)->post('/settings/billing/checkout', ['package' => $this->package->ulid, 'interval' => 'month'])->assertSessionHasErrors('package');
    expect($this->gateway->checkouts)->toHaveCount(1);
    $this->actingAs($this->agent)->get('/settings/billing')->assertForbidden();
});

it('makes the brokerage read-only for owners and staff after unpaid grace, never for paying agents', function (): void {
    expect($this->brokerage->readOnly())->toBeFalse();
    signed(brokerageEvent('evt_b1', 'checkout.session.completed', ['subscription' => 'sub_b', 'customer' => 'cus_b']));
    $this->actingAs($this->owner)->get('/settings/billing')->assertInertia(fn (Assert $page) => $page
        ->where('current.status', 'active')->where('current.package', 'Brokerage')->where('current.customer', 'cus_b'));

    signed(brokerageEvent('evt_b2', 'invoice.payment_failed', ['subscription' => 'sub_b']));
    $this->travel(8)->days();
    $this->artisan('billing:end-grace')->assertSuccessful();
    expect($this->brokerage->readOnly())->toBeTrue();

    $this->actingAs($this->owner)->post('/contacts', ['first_name' => 'Sam', 'email' => 's@x.test'])->assertRedirect('/settings/billing');
    $this->actingAs($this->owner)->get('/contacts')->assertOk();
    AgentSubscription::query()->create(['user_id' => $this->agent->id, 'agent_plan_id' => $this->pro->id, 'status' => 'active', 'price_cents' => 15_000]);
    $this->actingAs($this->agent)->post('/contacts', ['first_name' => 'Kim', 'email' => 'k@x.test'])->assertSessionHasNoErrors();

    signed(brokerageEvent('evt_b3', 'checkout.session.completed', ['subscription' => 'sub_b2', 'customer' => 'cus_b']));
    expect($this->brokerage->readOnly())->toBeFalse();
});

it('lets the brokerage pay part of an agent\'s plan and bills it monthly, once', function (): void {
    $sub = AgentSubscription::query()->create(['user_id' => $this->agent->id, 'agent_plan_id' => $this->pro->id, 'status' => 'active', 'price_cents' => 15_000, 'gateway_ref' => 'sub_a']);
    expect(fn () => $this->brokerage->setSubsidy($this->agent, 5_000, $this->owner))->toThrow(ValidationException::class, 'card');

    signed(brokerageEvent('evt_b1', 'checkout.session.completed', ['subscription' => 'sub_b', 'customer' => 'cus_b']));
    expect(fn () => $this->brokerage->setSubsidy($this->agent, 15_000, $this->owner))->toThrow(ValidationException::class);
    $this->actingAs($this->owner)->post('/settings/agent-plans-subsidy', ['agent' => $this->agent->ulid, 'amount' => '50'])->assertSessionHasNoErrors();
    expect($sub->fresh()?->subsidy_cents)->toBe(5_000)->and($this->gateway->amountChanges)->toBe([['subscription' => 'sub_a', 'cents' => 10_000]]);

    $sponsoredAgent = User::factory()->create();
    AgentSubscription::query()->create(['user_id' => $sponsoredAgent->id, 'agent_plan_id' => $this->pro->id, 'status' => 'active', 'price_cents' => 15_000, 'subsidy_cents' => 15_000, 'sponsored' => true]);

    $this->artisan('billing:bill-subsidies')->assertSuccessful();
    $this->artisan('billing:bill-subsidies')->assertSuccessful();
    expect($this->gateway->invoiceItems)->toHaveCount(1)
        // $50 subsidy + the sponsored plan at RightAlly's share only ($100 floor − 20% = $80).
        ->and($this->gateway->invoiceItems[0])->toMatchArray(['customer' => 'cus_b', 'cents' => 13_000]);
});

it('gives each brokerage a partner code and shows its prices from it', function (): void {
    $code = $this->brokerage->partnerCode();
    expect($code)->toMatch('/^[A-Z]{1,4}-[A-Z0-9]{4}$/')->and($this->brokerage->partnerCode())->toBe($code);

    $this->getJson('http://app.rightally.io/partners/'.strtolower($code))->assertOk()
        ->assertJsonPath('brokerage', $this->tenant->name)->assertJsonPath('plans.0.price_cents', 15_000)->assertJsonPath('plans.0.list_cents', 20_000);
    $this->getJson('http://app.rightally.io/partners/NOPE-0000')->assertNotFound();

    app(Pricing::class)->setPrice($this->pro, 15_000, false, $this->owner);
    $this->getJson('http://app.rightally.io/partners/'.$code)->assertJsonCount(0, 'plans');
});

it('lets the owner reject and refund an agent who paid: plan stopped, payment refunded, account closed, both told (reject and refund)', function (): void {
    Notification::fake();
    AgentSubscription::query()->create(['user_id' => $this->agent->id, 'agent_plan_id' => $this->pro->id, 'status' => 'active', 'price_cents' => 15_000, 'gateway_ref' => 'sub_agent']);
    $this->gateway->lastPaid['sub_agent'] = 15_000;
    $other = User::factory()->create();
    $this->actingAs($other)->withSession(['auth.password_confirmed_at' => time()])->post("/users/{$this->agent->ulid}/reject-refund", ['reason' => 'Not their license'])->assertForbidden();

    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])->post("/users/{$this->agent->ulid}/reject-refund", ['reason' => 'Not their license'])->assertRedirect();
    expect($this->gateway->refunds)->toBe([['subscription' => 'sub_agent', 'cents' => 15_000]])
        ->and($this->agent->fresh()->status->value)->toBe('deactivated')
        ->and(AgentSubscription::query()->where('user_id', $this->agent->id)->value('status'))->toBe('ended');
    Notification::assertSentTo($this->agent, RefundMail::class, fn ($m): bool => str_contains($m->line, '$150.00 has been refunded'));
    Notification::assertSentTo($this->owner, RefundMail::class);
});

it('stops an agent\'s plan and frees a covered seat when they leave, and gives a fresh grace period when they come back (Dec 2026)', function (): void {
    Notification::fake();
    $this->tenant->forceFill(['billing_model' => 'agent_pays'])->save();
    app(TenantContext::class)->set($this->tenant->fresh());
    $sub = AgentSubscription::query()->create(['user_id' => $this->agent->id, 'agent_plan_id' => $this->pro->id, 'status' => 'active', 'price_cents' => 15_000, 'gateway_ref' => 'sub_leaving']);
    $covered = User::factory()->create();
    $seat = AgentSubscription::query()->create(['user_id' => $covered->id, 'agent_plan_id' => $this->pro->id, 'status' => 'active', 'price_cents' => 0, 'gateway_ref' => 'covered', 'covered' => true]);
    $confirm = ['auth.password_confirmed_at' => time()];

    // Leaving: the paid plan stops renewing (no refund of this month) and the agent is told; the covered seat is free again.
    $this->actingAs($this->owner)->withSession($confirm)->post("/users/{$this->agent->ulid}/deactivate")->assertRedirect();
    expect($this->gateway->cancelled)->toBe(['sub_leaving'])->and($sub->fresh()->status)->toBe('ended')->and($this->gateway->refunds ?? [])->toBe([]);
    Notification::assertSentTo($this->agent, RefundMail::class, fn (RefundMail $m): bool => str_contains($m->line, "you won't be charged again"));
    $this->actingAs($this->owner)->withSession($confirm)->post("/users/{$covered->ulid}/deactivate")->assertRedirect();
    expect($seat->fresh()->status)->toBe('ended')->and($this->gateway->cancelled)->toBe(['sub_leaving']); // nothing to cancel for a covered seat

    // Coming back months later: the same account, and 14 days from today to choose a plan.
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00'));
    $this->actingAs($this->owner)->withSession($confirm)->post("/users/{$this->agent->ulid}/reactivate")->assertRedirect();
    expect(app(SeatGrace::class)->ends($this->agent->fresh())?->toDateString())->toBe('2027-01-03');
    Notification::assertSentTo($this->agent, RefundMail::class, fn (RefundMail $m): bool => str_contains($m->subject, 'Welcome back') && str_contains($m->line, 'January 3'));
});

it('stops plans still running for agents who left before plans stopped on leaving, and lists them (Dec 2026)', function (): void {
    Notification::fake();
    $sub = AgentSubscription::query()->create(['user_id' => $this->agent->id, 'agent_plan_id' => $this->pro->id, 'status' => 'active', 'price_cents' => 15_000, 'gateway_ref' => 'sub_old_leaver']);
    $this->agent->forceFill(['status' => UserStatus::Deactivated])->save(); // left earlier: nothing stopped then
    $stays = User::factory()->create();
    $kept = AgentSubscription::query()->create(['user_id' => $stays->id, 'agent_plan_id' => $this->pro->id, 'status' => 'active', 'price_cents' => 15_000, 'gateway_ref' => 'sub_stays']);

    $this->artisan('billing:stop-departed')->expectsOutputToContain($this->agent->name)->expectsOutputToContain('Stopped 1 plan(s)')->assertSuccessful();
    expect($this->gateway->cancelled)->toBe(['sub_old_leaver'])->and($sub->fresh()->status)->toBe('ended')->and($kept->fresh()->status)->toBe('active');
    $this->artisan('billing:stop-departed')->expectsOutputToContain('Stopped 0 plan(s)')->assertSuccessful(); // once only
});

it('won\'t sponsor an agent whose seat the package already covers, and has a default plan from the start (QA 18 Dec B070, B076)', function (): void {
    expect(app(Pricing::class)->isDefault($this->pro))->toBeTrue(); // the only plan offered, before the broker picks one
    AgentSubscription::query()->create(['user_id' => $this->agent->id, 'agent_plan_id' => $this->pro->id, 'status' => 'active', 'price_cents' => 0, 'covered' => true, 'gateway_ref' => 'covered']);
    expect(fn () => app(AgentPayments::class)->sponsor($this->agent, $this->pro, $this->owner))->toThrow(ValidationException::class);
    expect(AgentSubscription::query()->where('user_id', $this->agent->id)->where('covered', true)->value('status'))->toBe('active');
});
