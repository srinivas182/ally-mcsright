<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Transactions\Models\Deal;

/*
| UX2 (owner's design, Dec 2026): the dashboard's "Needs you today" and "Your numbers". A number is always worked out
| for the person looking at it: a number an owner shares with everyone shows each agent their own work only.
*/

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00:00'));
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create();
    $this->ann = User::factory()->create(['first_name' => 'Ann']);
    $this->ben = User::factory()->create(['first_name' => 'Ben']);
    $deal = fn (User $a, string $closedOn, int $price): Deal => Deal::query()->create([
        'type' => 'buyer', 'status' => 'closed', 'agent_user_id' => $a->id, 'street' => "{$price} Oak St", 'city' => 'Austin', 'state_code' => 'TX',
        'price_cents' => $price * 100, 'gci_cents' => $price * 3, 'closed_on' => $closedOn, 'closing_date' => $closedOn]);
    $deal($this->ann, '2026-12-05', 400000);
    $deal($this->ann, '2026-12-10', 300000);
    $deal($this->ben, '2026-12-12', 500000);
    $deal($this->ben, '2026-11-20', 200000);
});

it('shows starter numbers and what needs you until the owner adds their own', function (): void {
    $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->component('dashboard')
        ->has('needs')->where('numbers.0.measure', 'deals_closed')->where('numbers.0.value', 3)->where('numbers.0.id', null)
        ->where('numbers.1.measure', 'closed_volume')->has('numbers.1.trend', 6)
        ->where('numberChoices.canShare', true)->has('numberChoices.agents', 2));
});

it('adds an owner number shared with everyone, and shows each agent only their own work', function (): void {
    $this->actingAs($this->owner)->post('/dashboard/numbers', ['measure' => 'deals_closed', 'period' => 'month', 'whose' => 'all', 'goal' => 10, 'show' => 'progress', 'seen_by' => 'everyone'])
        ->assertRedirect();

    $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->count('numbers', 1)
        ->where('numbers.0.value', 3)->where('numbers.0.goal', 10)->where('numbers.0.foot', '7 to go')->where('numbers.0.mine', true));
    // Ann sees the shared number worked out for her own deals only.
    $this->actingAs($this->ann)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('numbers.0.value', 2)->where('numbers.0.mine', false));
});

it('keeps an agent\'s numbers to themselves and to their own work', function (): void {
    $this->actingAs($this->ann)->post('/dashboard/numbers', ['measure' => 'closed_volume', 'period' => 'month', 'whose' => 'all', 'seen_by' => 'everyone'])->assertRedirect();
    $this->actingAs($this->ann)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('numbers.0.value', 700000)->where('numbers.0.seen_by', 'me')
        ->where('numberChoices.canShare', false)->where('numberChoices.agents', []));
    $this->actingAs($this->ben)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('numbers.0.id', null)); // Ben still has the starter set

    // An agent cannot count another agent's work.
    $this->actingAs($this->ann)->post('/dashboard/numbers', ['measure' => 'deals_closed', 'period' => 'month', 'whose' => 'agent', 'agent' => $this->ben->ulid])
        ->assertSessionHasErrors('agent');
});

it('counts one agent, previews, changes, orders and takes numbers off', function (): void {
    $this->actingAs($this->owner)->getJson('/dashboard/numbers/preview?measure=deals_closed&period=month&whose=agent&agent='.$this->ben->ulid)
        ->assertOk()->assertJsonPath('tile.value', 1);

    $this->actingAs($this->owner)->post('/dashboard/numbers', ['measure' => 'deals_closed', 'period' => 'month', 'whose' => 'agent', 'agent' => $this->ben->ulid])->assertRedirect();
    $this->actingAs($this->owner)->post('/dashboard/numbers', ['measure' => 'closed_volume', 'period' => 'year', 'whose' => 'all', 'show' => 'trend'])->assertRedirect();
    $ids = collect($this->actingAs($this->owner)->get('/dashboard')->viewData('page')['props']['numbers'])->pluck('id')->all();
    expect($ids)->toHaveCount(2);

    $this->actingAs($this->owner)->post('/dashboard/numbers/order', ['ids' => array_reverse($ids)])->assertRedirect();
    $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('numbers.0.measure', 'closed_volume')->where('numbers.1.value', 1));

    // Someone else cannot change or remove them.
    $this->actingAs($this->ann)->put("/dashboard/numbers/{$ids[0]}", ['measure' => 'new_leads', 'period' => 'month'])->assertNotFound();
    $this->actingAs($this->ann)->delete("/dashboard/numbers/{$ids[0]}")->assertNotFound();

    $this->actingAs($this->owner)->put("/dashboard/numbers/{$ids[0]}", ['measure' => 'new_leads', 'period' => 'week'])->assertRedirect();
    $this->actingAs($this->owner)->delete("/dashboard/numbers/{$ids[1]}")->assertRedirect();
    $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->count('numbers', 1)->where('numbers.0.measure', 'new_leads'));
});

it('gives an agent the same top on their home: what needs them and their own numbers (sprint 5)', function (): void {
    $this->actingAs($this->ann)->get('/agent')->assertInertia(fn (Assert $p) => $p->component('agent/home')
        ->has('needs')->where('numbers.0.measure', 'deals_closed')->where('numbers.0.value', 2)->where('numberChoices.canShare', false)
        ->where('navigation.4.label', 'My website')->where('navigation.5.label', 'Learn and help')->where('navigation.6.label', 'My money'));
});
