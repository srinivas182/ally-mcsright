<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Billing\Catalogue;
use Modules\Billing\Gateway\FakeGateway;
use Modules\Billing\Gateway\PaymentGateway;
use Modules\Billing\MilestoneMail;
use Modules\Billing\Models\AgentSubscription;
use Modules\Billing\PartnerEarnings;
use Modules\Billing\PaymentSettings;
use Modules\Billing\Pricing;
use Modules\Core\Support\Connections;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-06-10 10:00'));
    config(['core.hq_host' => 'app.rightally.io']);
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create(['email' => 'boss@acme.test']);
    $this->pat = User::factory()->create(['first_name' => 'Pat']);
    $this->kim = User::factory()->create(['first_name' => 'Kim']);
    $this->gateway = new FakeGateway;
    app()->instance(PaymentGateway::class, $this->gateway);
    app(PaymentSettings::class)->setOptions(true, false, $this->owner);
    $catalogue = app(Catalogue::class);
    $catalogue->saveTiers([['min_paying_agents' => 1, 'percent' => '20']]);
    $this->pro = $catalogue->savePlan(null, ['key' => 'pro', 'name' => 'Pro', 'list_cents' => 20_000, 'floor_cents' => 10_000, 'features' => ['backoffice.basic']]);
    app(Pricing::class)->setPrice($this->pro, 15_000, true, $this->owner);
    foreach ([$this->pat, $this->kim] as $i => $agent) {
        AgentSubscription::query()->create(['user_id' => $agent->id, 'agent_plan_id' => $this->pro->id, 'status' => 'active', 'price_cents' => 15_000, 'gateway_ref' => 'sub_'.$i]);
    }
});

function paidInvoice(User $agent, string $invoice, int $paid = 15_900, int $tax = 900): void
{
    $event = ['id' => 'evt_'.$invoice, 'type' => 'invoice.paid', 'data' => ['object' => ['id' => $invoice, 'subscription' => 'sub', 'amount_paid' => $paid, 'tax' => $tax,
        'subscription_details' => ['metadata' => ['tenant_id' => (string) test()->tenant->id, 'user_id' => (string) $agent->id]]]]];
    test()->call('POST', 'http://app.rightally.io/billing/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => 'fake-signature', 'CONTENT_TYPE' => 'application/json'], json_encode($event));
}

function hook(array $event): void
{
    test()->call('POST', 'http://app.rightally.io/billing/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => 'fake-signature', 'CONTENT_TYPE' => 'application/json'], json_encode($event));
}

it('records what agents actually paid, without sales tax, once per invoice', function (): void {
    paidInvoice($this->pat, 'in_1');
    paidInvoice($this->pat, 'in_1');

    $row = DB::table('billing_collections')->sole();
    expect((int) $row->amount_cents)->toBe(15_000)->and((int) $row->price_cents)->toBe(15_000)->and((int) $row->floor_cents)->toBe(10_000)->and($row->month)->toBe('2026-06');
});

it('creates the monthly statement: commission on the floor plus all of the markup, per agent', function (): void {
    paidInvoice($this->pat, 'in_1');
    paidInvoice($this->kim, 'in_2');
    $earnings = app(PartnerEarnings::class);

    $s = $earnings->statement($this->tenant, '2026-06');
    expect($s['paying_agents'])->toBe(2)->and($s['commission_cents'])->toBe(4_000)->and($s['markup_cents'])->toBe(10_000)->and($s['payable_cents'])->toBe(14_000)
        ->and(json_decode((string) $s['lines'], true)[0])->toMatchArray(['agent' => 'Pat '.$this->pat->last_name, 'commission_cents' => 2_000, 'markup_cents' => 5_000]);
    $earnings->statement($this->tenant, '2026-06');
    expect(DB::table('billing_partner_statements')->count())->toBe(1);
});

it('reverses earnings for a refund on the next statement, once', function (): void {
    paidInvoice($this->pat, 'in_1');
    app(PartnerEarnings::class)->statement($this->tenant, '2026-06');
    hook(['id' => 'evt_r1', 'type' => 'charge.refunded', 'data' => ['object' => ['invoice' => 'in_1', 'amount_refunded' => 15_000]]]);

    $july = app(PartnerEarnings::class)->statement($this->tenant, '2026-07');
    $august = app(PartnerEarnings::class)->statement($this->tenant, '2026-08');
    expect($july['adjustments_cents'])->toBe(-7_000)->and($august['adjustments_cents'])->toBe(0);
});

it('carries amounts until payouts are set up and reach the minimum, then pays once', function (): void {
    paidInvoice($this->pat, 'in_1');
    $this->travelTo(CarbonImmutable::parse('2026-07-02 06:00'));
    $this->artisan('billing:partner-payouts')->assertSuccessful();
    expect(DB::table('billing_partner_statements')->where('month', '2026-06')->value('status'))->toBe('carried')->and($this->gateway->transfers)->toBe([]);

    // Owner connects Stripe; Stripe confirms the account can receive payouts.
    $location = (string) $this->actingAs($this->owner)->post('/settings/partner/connect', [], ['X-Inertia' => 'true'])->headers->get('X-Inertia-Location');
    expect($location)->toStartWith('https://connect.example/onboard/acct_fake_');
    $account = (string) $this->tenant->fresh()?->getAttribute('connect_account');
    hook(['id' => 'evt_a1', 'type' => 'account.updated', 'data' => ['object' => ['id' => $account, 'payouts_enabled' => true, 'details_submitted' => true]]]);
    expect((bool) $this->tenant->fresh()?->getAttribute('connect_ready'))->toBeTrue();

    paidInvoice($this->kim, 'in_2');
    $this->travelTo(CarbonImmutable::parse('2026-08-02 06:00'));
    $this->artisan('billing:partner-payouts')->assertSuccessful();
    $this->artisan('billing:partner-payouts')->assertSuccessful();

    $july = DB::table('billing_partner_statements')->where('month', '2026-07')->sole();
    expect((int) $july->carried_in_cents)->toBe(7_000)->and((int) $july->payable_cents)->toBe(14_000)->and($july->status)->toBe('paid')
        ->and($this->gateway->transfers)->toHaveCount(1)->and(array_values($this->gateway->transfers)[0])->toMatchArray(['account' => $account, 'cents' => 14_000]);
});

it('holds amounts under the minimum payout', function (): void {
    app(Catalogue::class)->saveTiers([['min_paying_agents' => 1, 'percent' => '1']]);
    app(Pricing::class)->setPrice($this->pro, 10_000, true, $this->owner);
    AgentSubscription::query()->update(['price_cents' => 10_000]);
    $this->tenant->forceFill(['connect_account' => 'acct_x', 'connect_ready' => true])->save();
    paidInvoice($this->pat, 'in_1', 10_000, 0);

    app(PartnerEarnings::class)->statement($this->tenant->fresh(), '2026-06');
    expect(app(PartnerEarnings::class)->payout($this->tenant->fresh(), '2026-06'))->toBe('carried');
});

it('shows owners their partner earnings', function (): void {
    paidInvoice($this->pat, 'in_1');

    $this->actingAs($this->owner)->get('/settings/partner')->assertInertia(fn (Assert $page) => $page
        ->component('settings/partner')->where('thisMonth.commission_cents', 2_000)->where('thisMonth.markup_cents', 5_000)
        ->where('byPlan.0.agents', 2)->where('connect.ready', false));
    $this->actingAs($this->pat)->get('/settings/partner')->assertForbidden();
});

it('takes the agents\' share off the brokerage\'s next bill first, a line per plan, and carries only what is above the fee (owner, Dec 2026)', function (): void {
    DB::connection(Connections::control())->table('billing_tenant_subscriptions')->insert(['tenant_id' => $this->tenant->id, 'package_id' => 1, 'interval' => 'month',
        'status' => 'active', 'price_cents' => 49_900, 'customer_ref' => 'cus_acme', 'created_at' => now(), 'updated_at' => now()]);
    paidInvoice($this->pat, 'in_1');
    paidInvoice($this->kim, 'in_2');
    $this->travelTo(CarbonImmutable::parse('2026-07-02 06:00'));
    $this->artisan('billing:partner-payouts')->assertSuccessful();
    $this->artisan('billing:partner-payouts')->assertSuccessful();

    // $140 share against a $499 fee: all of it off the bill; no payout.
    $june = DB::table('billing_partner_statements')->where('month', '2026-06')->sole();
    expect($june->status)->toBe('offset')->and((int) $june->offset_cents)->toBe(14_000)->and($this->gateway->transfers)->toBe([])
        ->and($this->gateway->invoiceItems)->toBe([['customer' => 'cus_acme', 'cents' => -14_000, 'description' => 'Your agents\' share, June 2026: 2 agents on Pro (20% share plus your markup)']]);

    // A $100 fee: $100 off the bill, the other $40 carried (no payout account yet) and taken off next month's bill.
    DB::connection(Connections::control())->table('billing_tenant_subscriptions')->update(['price_cents' => 10_000]);
    $this->gateway->invoiceItems = [];
    $this->travelTo(CarbonImmutable::parse('2026-07-10 10:00'));
    paidInvoice($this->pat, 'in_3');
    paidInvoice($this->kim, 'in_4');
    $this->travelTo(CarbonImmutable::parse('2026-08-02 06:00'));
    $this->artisan('billing:partner-payouts')->assertSuccessful();
    $july = DB::table('billing_partner_statements')->where('month', '2026-07')->sole();
    expect($july->status)->toBe('carried')->and((int) $july->offset_cents)->toBe(10_000)->and(array_sum(array_column($this->gateway->invoiceItems, 'cents')))->toBe(-10_000)
        ->and($this->gateway->invoiceItems[1])->toMatchArray(['cents' => 4_000]);

    $this->gateway->invoiceItems = [];
    $this->travelTo(CarbonImmutable::parse('2026-09-02 06:00'));
    $this->artisan('billing:partner-payouts')->assertSuccessful();
    $aug = DB::table('billing_partner_statements')->where('month', '2026-08')->sole();
    expect((int) $aug->carried_in_cents)->toBe(4_000)->and($aug->status)->toBe('offset')
        ->and($this->gateway->invoiceItems)->toBe([['customer' => 'cus_acme', 'cents' => -4_000, 'description' => 'Your share from earlier months']]);
});

it('congratulates the owner once when the agents\' share reaches half, all, then twice the fee (owner, Dec 2026)', function (): void {
    Notification::fake();
    $control = DB::connection(Connections::control());
    $control->table('billing_tenant_subscriptions')->insert(['tenant_id' => $this->tenant->id, 'package_id' => 1, 'interval' => 'month',
        'status' => 'active', 'price_cents' => 25_000, 'customer_ref' => 'cus_acme', 'created_at' => now(), 'updated_at' => now()]);
    $month = function (string $paidOn, string $runOn, string $a, string $b): void {
        $this->travelTo(CarbonImmutable::parse($paidOn));
        paidInvoice($this->pat, $a);
        paidInvoice($this->kim, $b);
        $this->travelTo(CarbonImmutable::parse($runOn));
        $this->artisan('billing:partner-payouts')->assertSuccessful();
    };

    // $140 of a $250 fee: half.
    $month('2026-06-10 10:00', '2026-07-02 06:00', 'in_1', 'in_2');
    Notification::assertSentTo($this->owner, MilestoneMail::class, fn ($n): bool => $n->milestone === 50);
    $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn ($p) => $p->where('milestone.milestone', 50)->where('milestone.headline', 'Your agents now cover half your RightAlly bill'));
    $id = $control->table('billing_partner_milestones')->value('id');
    $this->actingAs($this->owner)->post('/settings/partner/milestones/'.$id.'/seen')->assertRedirect();
    $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn ($p) => $p->where('milestone', null));

    // Same again: nothing new. Then a $100 fee: all of it.
    $month('2026-07-10 10:00', '2026-08-02 06:00', 'in_3', 'in_4');
    Notification::assertSentToTimes($this->owner, MilestoneMail::class, 1);
    $control->table('billing_tenant_subscriptions')->update(['price_cents' => 6_000]);
    // $140 against $60: past all and twice at once; only "twice" is announced.
    $month('2026-08-10 10:00', '2026-09-02 06:00', 'in_5', 'in_6');
    Notification::assertSentToTimes($this->owner, MilestoneMail::class, 2);
    expect($control->table('billing_partner_milestones')->orderBy('milestone')->pluck('milestone')->all())->toBe([50, 100, 200]);
    $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn ($p) => $p->where('milestone.milestone', 200)->where('milestone.headline', 'Your agents now pay you about $80 a month'));
});
