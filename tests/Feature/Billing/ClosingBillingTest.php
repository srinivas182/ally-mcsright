<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Billing\Gateway\FakeGateway;
use Modules\Billing\Gateway\PaymentGateway;
use Modules\Billing\Models\AgentPlan;
use Modules\Billing\Models\AgentSubscription;
use Modules\Core\Hq\HqDashboard;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Actions\TenantLifecycle;

/*
| Closing a brokerage stops its payments (Dec 2026): its own subscription and its agents' paid plans end at the close
| of the period already paid. Reopening within 30 days switches them back on. If the provider can't be reached, the
| plan shows in HQ's To do to be stopped by hand.
*/

beforeEach(function (): void {
    $this->tenant = $this->onTenantHost('acme');
    $this->gateway = new FakeGateway;
    app()->instance(PaymentGateway::class, $this->gateway);
    $this->control = DB::connection(Connections::control());
    $this->control->table('billing_tenant_subscriptions')->insert(['tenant_id' => $this->tenant->id, 'package_id' => 1, 'interval' => 'month', 'status' => 'active',
        'price_cents' => 29_900, 'gateway_ref' => 'sub_brokerage', 'customer_ref' => 'cus_b', 'created_at' => now(), 'updated_at' => now()]);
    $plan = AgentPlan::query()->create(['key' => 'pro', 'name' => 'Pro', 'list_cents' => 15_000, 'floor_cents' => 10_000, 'features' => []]);
    $paid = User::factory()->create();
    $sponsored = User::factory()->create();
    $this->paid = AgentSubscription::query()->create(['user_id' => $paid->id, 'agent_plan_id' => $plan->id, 'status' => 'active', 'price_cents' => 15_000, 'gateway_ref' => 'sub_agent']);
    $this->sponsored = AgentSubscription::query()->create(['user_id' => $sponsored->id, 'agent_plan_id' => $plan->id, 'status' => 'active', 'price_cents' => 15_000,
        'subsidy_cents' => 15_000, 'sponsored' => true, 'gateway_ref' => 'sponsored']);
    $this->status = fn (): string => (string) $this->control->table('billing_tenant_subscriptions')->where('tenant_id', $this->tenant->id)->value('status');
});

it('stops the brokerage and its agents\' paid plans at the end of the paid period when it closes', function (): void {
    app(TenantLifecycle::class)->close($this->tenant, 'Testing');

    expect($this->gateway->cancelled)->toEqualCanonicalizing(['sub_brokerage', 'sub_agent'])
        ->and(($this->status)())->toBe('closing')
        ->and($this->paid->fresh()->status)->toBe('closing')
        ->and($this->sponsored->fresh()->status)->toBe('active'); // nothing at the provider to stop
});

it('switches the plans back on when the brokerage reopens within the 30 days', function (): void {
    $lifecycle = app(TenantLifecycle::class);
    $lifecycle->close($this->tenant, 'Testing');
    $lifecycle->reactivate($this->tenant->fresh());

    expect($this->gateway->resumed)->toEqualCanonicalizing(['sub_brokerage', 'sub_agent'])
        ->and($this->gateway->cancelled)->toBe([])
        ->and(($this->status)())->toBe('active')
        ->and($this->paid->fresh()->status)->toBe('active');
});

it('shows HQ what the provider did not stop, so HQ stops it by hand', function (): void {
    $this->gateway->failCancel = true;
    app(TenantLifecycle::class)->close($this->tenant, 'Testing');

    expect(($this->status)())->toBe('unstopped')->and($this->paid->fresh()->status)->toBe('unstopped');
    $todo = collect(app(HqDashboard::class)->todo())->keyBy('key');
    expect($todo['unstopped']['count'])->toBe(1);
});
