<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Billing\Credits\CreditLedger;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use Modules\Team\Ideas\IdeaMail;

/*
| Owner's request (Dec 2026): ideas from brokers, staff and agents. Private to each brokerage; HQ groups, plans and
| releases them; everyone who asked is told, and thanked with AI credits on release.
*/

const IDEAS_HQ = 'http://app.rightally.io';

beforeEach(function (): void {
    Notification::fake();
    config(['core.hq_host' => 'app.rightally.io']);
    $this->artisan('tenants:bootstrap-hq');
    $this->staff = app(TenantContext::class)->runAs(Tenant::query()->where('type', 'hq')->sole(), fn () => User::factory()->hqStaff()->create());
    $this->oak = $this->onTenantHost('oak');
    $this->owner = User::factory()->owner()->create();
    $this->pine = $this->onTenantHost('pine');
    $this->agent = User::factory()->create(['kind' => UserKind::Agent]);
});

it('takes ideas from anyone in a brokerage, keeps them private, and thanks everyone who asked when it is released', function (): void {
    $this->useTenantHost($this->oak);
    $this->actingAs($this->owner)->post('/ideas', ['body' => 'Short'])->assertSessionHasErrors('body');
    $this->actingAs($this->owner)->post('/ideas', ['body' => 'Birthday reminders for clients. So agents can send a card.', 'page' => '/contacts', 'may_name' => true])->assertRedirect();
    $this->useTenantHost($this->pine);
    $this->actingAs($this->agent)->post('/ideas', ['body' => 'Remind me of client birthdays please'])->assertRedirect();
    $this->actingAs($this->agent)->get('/ideas')->assertInertia(fn (Assert $p) => $p->component('ideas')->has('mine', 1)->where('mine.0.title', 'Remind me of client birthdays please'));

    // HQ: both listed; grouped; planned needs a public title.
    auth()->logout();
    $this->actingAs($this->staff)->get(IDEAS_HQ.'/hq/ideas')->assertInertia(fn (Assert $p) => $p->component('hq/ideas')->has('ideas', 2));
    $db = DB::connection(Connections::control());
    [$first, $second] = $db->table('ideas')->orderBy('id')->pluck('ulid')->all();
    $this->actingAs($this->staff)->post(IDEAS_HQ.'/hq/ideas/'.$second.'/group', ['into' => $first])->assertRedirect();
    $this->actingAs($this->staff)->get(IDEAS_HQ.'/hq/ideas')->assertInertia(fn (Assert $p) => $p->has('ideas', 1)->where('ideas.0.asks', 2)->where('ideas.0.brokerages', 2));
    $this->actingAs($this->staff)->post(IDEAS_HQ.'/hq/ideas/'.$first, ['status' => 'planned'])->assertSessionHasErrors('public_title');
    $this->actingAs($this->staff)->post(IDEAS_HQ.'/hq/ideas/'.$first, ['status' => 'planned', 'public_title' => 'Client birthday reminders'])->assertRedirect();
    Notification::assertSentTo([$this->owner, $this->agent], IdeaMail::class, fn (IdeaMail $m): bool => $m->status === 'planned');
    $csv = $this->actingAs($this->staff)->get(IDEAS_HQ.'/hq/ideas/export.csv')->assertOk()->streamedContent();
    expect($csv)->toContain('Client birthday reminders')->toContain('Remind me of client birthdays please');

    // The public list shows HQ's words only, with votes; the agent sees their idea as planned.
    auth()->logout();
    $this->useTenantHost($this->pine);
    $this->actingAs($this->agent)->get('/ideas')->assertInertia(fn (Assert $p) => $p->where('roadmap.0.title', 'Client birthday reminders')->where('mine.0.status', 'planned'));
    $this->actingAs($this->agent)->post('/ideas/'.$first.'/vote')->assertRedirect();
    $this->actingAs($this->agent)->get('/ideas')->assertInertia(fn (Assert $p) => $p->where('roadmap.0.votes', 1)->where('roadmap.0.voted', true));

    // Released: 500 credits to the first to ask (the owner's brokerage pool), 100 to the agent; once.
    auth()->logout();
    $this->actingAs($this->staff)->post(IDEAS_HQ.'/hq/ideas/'.$first, ['status' => 'released', 'public_title' => 'Client birthday reminders'])->assertRedirect();
    $this->actingAs($this->staff)->post(IDEAS_HQ.'/hq/ideas/'.$first, ['status' => 'building', 'public_title' => 'Client birthday reminders'])->assertRedirect();
    $this->actingAs($this->staff)->post(IDEAS_HQ.'/hq/ideas/'.$first, ['status' => 'released', 'public_title' => 'Client birthday reminders'])->assertRedirect();
    expect($db->table('ideas')->orderBy('id')->pluck('credits_given')->all())->toBe([500, 100]);
    app(TenantContext::class)->runAs($this->pine, fn () => expect(app(CreditLedger::class)->balanceOf($this->agent->id))->toBe(100));
    app(TenantContext::class)->runAs($this->oak, fn () => expect(app(CreditLedger::class)->balanceOf(null))->toBeGreaterThanOrEqual(500));
});

it('is HQ only on the HQ side', function (): void {
    $this->useTenantHost($this->oak);
    $this->actingAs($this->owner)->get('/hq/ideas')->assertNotFound();
});
