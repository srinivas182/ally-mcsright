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
use Modules\Billing\PaymentSettings;
use Modules\Billing\Pricing;
use Modules\Compensation\Actions\ManagePlans;
use Modules\Compensation\Enums\PlanType;
use Modules\Compensation\Models\PlanAssignment;
use Modules\Compensation\RevenueShare\Sponsorships;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\TenantContext;
use Modules\Recruiting\Http\MyNetworkController;
use Modules\Recruiting\JoinMail;
use Modules\Recruiting\SelfJoin;
use Modules\Roster\Verification\ServiceVerifier;

/*
| CM4: every agent has a join link. A new agent with a valid licence picks a pack, pays, and is placed under the
| agent whose link they used straight away (no approval).
*/

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-06-01 10:00'));
    config(['core.hq_host' => 'app.rightally.io']);
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create();
    $this->sponsor = User::factory()->create(['first_name' => 'James', 'last_name' => 'Smith']);
    $this->gateway = new FakeGateway;
    app()->instance(PaymentGateway::class, $this->gateway);
    app(PaymentSettings::class)->setOptions(true, false, $this->owner);
    $catalogue = app(Catalogue::class);
    $catalogue->saveTiers([['min_paying_agents' => 1, 'percent' => '20']]);
    $this->pro = $catalogue->savePlan(null, ['key' => 'pro', 'name' => 'Pro', 'list_cents' => 20_000, 'floor_cents' => 10_000, 'features' => ['backoffice.basic']]);
    app(Pricing::class)->setPrice($this->pro, 15_000, true, $this->owner);
    DB::connection(Connections::control())->table('idx_states')->insertOrIgnore(['code' => 'TX', 'name' => 'Texas', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    DB::connection(Connections::control())->table('idx_states')->insertOrIgnore(['code' => 'CA', 'name' => 'California', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    $this->tenant->forceFill(['state_code' => 'TX'])->save(); // FX2: the brokerage's home state, until its licences are on file
    $this->code = app(SelfJoin::class)->codeFor($this->sponsor);
});

function joinForm(array $over = []): array
{
    return $over + ['first_name' => 'Nina', 'last_name' => 'Ortiz', 'email' => 'nina@example.test', 'phone' => '+15125550101',
        'password' => 'a-strong-password-1', 'password_confirmation' => 'a-strong-password-1', 'licence_state' => 'TX', 'licence_number' => 'test',
        'pack' => test()->pro->ulid, 'agree' => true];
}

it('keeps the join page light for a visitor who uses dark mode, so nothing is white on white (QA: Dinakar B002)', function (): void {
    $html = (string) $this->withUnencryptedCookie('appearance', 'dark')->get("/join/{$this->code}")->assertOk()->getContent();
    expect($html)->toMatch('/<html[^>]*data-light-only/')->not->toMatch('/<html[^>]*class="[^"]*\\bdark\\b/');
});

it('shows the join page with the sponsor and the packs', function (): void {
    $this->get("/join/{$this->code}")->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertInertia(fn (Assert $page) => $page
        ->component('public/join')->where('sponsor.name', 'James Smith')->where('packs.0.name', 'Pro')->where('packs.0.price_cents', 15_000));
    $this->get('/join/zzzzzzzz')->assertInertia(fn (Assert $page) => $page->where('sponsor', null)->where('unknownCode', true));

    // QA 15 Dec (Lakshmi B008, B016): the plan the broker made the default is marked, so the join page starts on it.
    // QA 18 Dec (B076): before the broker picks one, the first plan offered is the default.
    $this->get("/join/{$this->code}")->assertInertia(fn (Assert $page) => $page->where('packs.0.default', true));
    $this->actingAs($this->owner)->post('/settings/agent-plans/'.$this->pro->ulid, ['price' => 150, 'offered' => true, 'default' => true])
        ->assertRedirect()->assertInertiaFlash('toast.message', 'Pro is now the plan new agents start with on your Join us page.');
    auth()->logout();
    $this->get("/join/{$this->code}")->assertInertia(fn (Assert $page) => $page->where('packs.0.default', true));
});

it('checks the license, sends the new agent to pay, and places them under the sponsor once paid', function (): void {
    $this->post("/join/{$this->code}", joinForm(), ['X-Inertia' => 'true'])->assertStatus(409)->assertHeader('X-Inertia-Location', 'https://checkout.example/session/1');
    $nina = User::query()->where('email', 'nina@example.test')->sole();
    expect($nina->status)->toBe(UserStatus::Invited)
        ->and($this->gateway->checkouts[0]['successUrl'])->toEndWith('/join/done')
        ->and(DB::table('roster_credentials')->where('user_id', $nina->id)->value('number'))->toBe('test');

    // The payment arrives: placed now, under James, no approval needed.
    $this->call('POST', 'http://app.rightally.io/billing/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => 'fake-signature', 'CONTENT_TYPE' => 'application/json'],
        json_encode(['id' => 'evt_join', 'type' => 'checkout.session.completed', 'data' => ['object' => ['subscription' => 'sub_9', 'customer' => 'cus_9', 'metadata' => [
            'tenant_id' => (string) $this->tenant->id, 'user_id' => (string) $nina->id, 'agent_plan_id' => (string) $this->pro->id, 'price_cents' => '15000']]]]))
        ->assertJson(['processed' => true]);

    expect($nina->fresh()->status)->toBe(UserStatus::Active)
        ->and(app(Sponsorships::class)->sponsorOf($nina->id, CarbonImmutable::today()))->toBe($this->sponsor->id);
});

it('refuses missing details, a used email and an unchosen pack', function (): void {
    $this->post("/join/{$this->code}", joinForm(['agree' => false, 'password_confirmation' => 'different-one-xx']))->assertSessionHasErrors(['agree', 'password']);
    $this->post("/join/{$this->code}", joinForm(['email' => $this->sponsor->email]))->assertSessionHasErrors('email');
    $this->post("/join/{$this->code}", joinForm(['pack' => null]))->assertSessionHasErrors('pack');
    $this->post("/join/{$this->code}", joinForm(['email' => 'nina@', 'phone' => '555-01']))->assertSessionHasErrors(['email', 'phone']);
    expect(User::query()->where('email', 'nina@example.test')->exists())->toBeFalse();

    // Dec 2026: an agent who left and tries to join again keeps their old account: the broker is asked to reopen it.
    $left = User::factory()->create(['first_name' => 'Lena', 'last_name' => 'Left', 'status' => UserStatus::Deactivated]);
    $this->post("/join/{$this->code}", joinForm(['email' => $left->email]))->assertSessionHasErrors(['email' => 'Welcome back! You already have an account here from before. We have asked your broker to reopen it, with your website, contacts and history as you left them. You will get an email when it is ready.']);
    expect(DB::connection(Connections::cell())->table('user_notices')->where('user_id', $this->owner->id)->where('type', 'rejoin_request')->value('title'))->toBe('Lena Left wants to come back');
});

it('gives agents their link on their dashboard', function (): void {
    $this->actingAs($this->sponsor)->get('/agent')->assertInertia(fn (Assert $page) => $page->where('joinLink', fn ($l) => str_ends_with((string) $l, "/join/{$this->code}")));
});

it('lets the owner set the join page: words, video and extra states', function (): void {
    DB::connection(Connections::control())->table('idx_states')->insertOrIgnore(['code' => 'FL', 'name' => 'Florida', 'enabled' => false, 'created_at' => now(), 'updated_at' => now()]);
    $this->actingAs($this->owner)->post('/recruiting/join-page', ['headline' => 'Grow with us', 'pitch' => 'Top split.', 'reasons' => "Great tools\nGreat team",
        'video' => 'javascript:alert(1)', 'extra_states' => ['FL']])->assertSessionHasErrors('video');
    $this->actingAs($this->owner)->post('/recruiting/join-page', ['headline' => 'Grow with us', 'pitch' => 'Top split.', 'reasons' => "Great tools\nGreat team",
        'video' => 'https://youtu.be/dQw4w9WgXcQ', 'extra_states' => ['FL']])->assertRedirect();

    $this->get("/join/{$this->code}")->assertInertia(fn (Assert $page) => $page
        ->where('page.headline', 'Grow with us')->where('page.reasons', ['Great tools', 'Great team'])
        ->where('page.video', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ')->where('states', ['FL' => 'Florida']));
    $this->actingAs($this->sponsor)->get('/recruiting/join-page')->assertForbidden();
});

it('makes each agent a join code people can read, from their name (AG1)', function (): void {
    expect($this->code)->toBe('jamessmith');
    $twin = User::factory()->create(['first_name' => 'James', 'last_name' => 'Smith']);
    expect(app(SelfJoin::class)->codeFor($twin))->toBe('jamessmith2')
        ->and(app(SelfJoin::class)->codeFor(User::factory()->create(['first_name' => 'Al', 'last_name' => 'Ng'])))->toMatch('/^alng\d{2}$/');
});

it('counts link opens once per visitor, and shows the agent their network numbers (AG1)', function (): void {
    $this->get("/join/{$this->code}");
    $this->get("/join/{$this->code}"); // same visitor: counted once
    $this->post("/join/{$this->code}", joinForm(), ['X-Inertia' => 'true']); // started (waiting for payment)

    $this->actingAs($this->sponsor)->get('/my-network')->assertOk()->assertInertia(fn (Assert $page) => $page->component('recruiting/my-network')
        ->where('joins.opens', 1)->where('joins.started', 1)->where('joins.joined', 0)
        ->where('direct', 0)->where('closed.deals', 0)->where('revenue_share_cents', 0)
        ->where('link', fn ($l) => str_ends_with((string) $l, '/join/jamessmith'))
        ->where('paid_cents', 0)->where('waiting_cents', 0)->where('revenue_share_on', false)->missing('tree'));
    $this->actingAs($this->owner)->get('/my-network')->assertOk();

    // AG1b: the tree has its own tab.
    $nina = User::query()->where('email', 'nina@example.test')->sole();
    $nina->forceFill(['status' => UserStatus::Active])->save();
    app(Sponsorships::class)->set($nina, $this->sponsor, CarbonImmutable::parse('2026-05-01'));
    $this->actingAs($this->sponsor)->get('/my-network/tree')->assertOk()->assertInertia(fn (Assert $page) => $page->component('recruiting/network-tree')
        ->where('direct', 1)->where('tree.0.name', 'Nina Ortiz')->where('tree.0.level', 1));
});

it('sends the short link on the website on to the join page, keeping the agent (AG1)', function (): void {
    $this->get("/join/{$this->code}")->assertOk(); // the back office join page still answers
    $response = app(MyNetworkController::class)->fromWebsite(request(), app(SelfJoin::class), $this->code);
    expect($response->getTargetUrl())->toEndWith("/join/{$this->code}");
    expect(app(MyNetworkController::class)->fromWebsite(request(), app(SelfJoin::class), 'nobody12')->getTargetUrl())->toEndWith('/join');
});

it('lets a new agent pick revenue share or a flat fee, told in plain words, and places them on it (AG4)', function (): void {
    $plans = app(ManagePlans::class);
    $share = $plans->create(PlanType::Commission, 'Revenue share', ['split' => ['mode' => 'percentage', 'agent_percent' => '90'],
        'cap' => ['amount_cents' => 1_600_000, 'anchor' => 'anniversary'], 'post_cap' => ['fee' => ['calc' => 'flat', 'amount' => 50_000]],
        'revenue_share' => ['basis' => 'company_dollar', 'levels' => ['20', '20', '20', '20', '20']]]);
    $plans->publish($share->versions()->sole(), CarbonImmutable::parse('2026-01-01'));
    $flat = $plans->create(PlanType::Commission, 'Flat fee', ['split' => ['mode' => 'flat_fee', 'bands' => [['up_to_price_cents' => null, 'fee_cents' => 50_000]]]]);
    $plans->publish($flat->versions()->sole(), CarbonImmutable::parse('2026-01-01'));
    $plans->setDefault($share->fresh());

    // Not offered yet: no choice, they join on the default plan.
    $this->get("/join/{$this->code}")->assertInertia(fn (Assert $page) => $page->where('plans', []));

    $this->actingAs($this->owner)->post("/compensation/plans/{$share->ulid}/join", ['offered' => true])->assertSessionHasNoErrors();
    $this->post("/compensation/plans/{$flat->ulid}/join", ['offered' => true])->assertSessionHasNoErrors();
    auth()->logout();

    $this->get("/join/{$this->code}")->assertInertia(fn (Assert $page) => $page->has('plans', 2)
        ->where('plans.0.name', 'Revenue share')
        ->where('plans.0.lines', ['You keep 90% of each commission; the brokerage keeps 10%.',
            'The brokerage\'s share stops at $16,000 a year (your cap). Your year starts on the day you join.',
            'After you cap, you pay $500 a deal for the rest of that year.', 'Earn revenue share on the agents you bring in, 5 levels deep.'])
        ->where('plans.1.lines', ['You keep 100% of each commission, less a flat $500 per deal.']));

    $this->post("/join/{$this->code}", joinForm(['plan' => null]))->assertSessionHasErrors('plan');
    $this->post("/join/{$this->code}", joinForm(['plan' => $flat->ulid]), ['X-Inertia' => 'true'])->assertStatus(409);
    $nina = User::query()->where('email', 'nina@example.test')->sole();
    app(SelfJoin::class)->place($nina->id);

    expect(PlanAssignment::query()->where('agent_user_id', $nina->id)->sole()->plan_id)->toBe($flat->id);
});

it('only offers a published plan to new agents, and stops when it is archived (AG4)', function (): void {
    $plans = app(ManagePlans::class);
    $draft = $plans->create(PlanType::Commission, 'Draft plan', ['split' => ['mode' => 'percentage', 'agent_percent' => '80']]);
    $this->actingAs($this->owner)->post("/compensation/plans/{$draft->ulid}/join", ['offered' => true])->assertSessionHasErrors('plan');
    $plans->publish($draft->versions()->sole(), CarbonImmutable::parse('2026-01-01'));
    $this->post("/compensation/plans/{$draft->ulid}/join", ['offered' => true])->assertSessionHasNoErrors();
    expect(app(SelfJoin::class)->plans())->toHaveCount(1);
    $plans->archive($draft->fresh());
    expect(app(SelfJoin::class)->plans())->toBe([]);
});

it('only lets agents join from states where the brokerage is licensed, never every state (FX2)', function (): void {
    // No licence on file: the brokerage's home state only.
    $this->get("/join/{$this->code}")->assertInertia(fn (Assert $page) => $page->where('states', ['TX' => 'Texas']));
    $this->post("/join/{$this->code}", joinForm(['licence_state' => 'CA']))->assertSessionHasErrors('licence_state');

    // No state known at all: joining online is not open yet.
    $this->tenant->forceFill(['state_code' => null])->save();
    app(TenantContext::class)->set($this->tenant->fresh());
    $this->get("/join/{$this->code}")->assertInertia(fn (Assert $page) => $page->where('states', []));
});

it('shows who referred the new agent: their sponsor, or the company account when there is none (FX3)', function (): void {
    $this->get("/join/{$this->code}")->assertInertia(fn (Assert $page) => $page->where('sponsor.name', $this->sponsor->name)->where('suggested', false));
    $this->get('/join')->assertInertia(fn (Assert $page) => $page->where('sponsor', null)->where('root', $this->owner->name));

    // A code typed on the form (or the whole link pasted) names the sponsor; an unknown one is refused.
    $this->post('/join', joinForm(['referral' => 'nobody99']))->assertSessionHasErrors('referral');
    $this->post('/join', joinForm(['referral' => 'https://acme.rightally.site/join/'.$this->code.'?utm_source=x']), ['X-Inertia' => 'true'])->assertStatus(409);
    expect(DB::connection(Connections::cell())->table('recruiting_join_applications')->value('sponsor_user_id'))->toBe($this->sponsor->id);
});

it('finds the agent who referred someone by phone, email or code for Change, and nothing else (FX4)', function (): void {
    $this->sponsor->forceFill(['phone' => '+15125550199', 'email' => 'james@acme.test'])->save();
    $find = fn (string $q) => $this->postJson('/join/referrer', ['contact' => $q])->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    $find('(512) 555-0199')->assertExactJson(['found' => true, 'name' => 'James Smith', 'code' => $this->code]);
    $find('JAMES@acme.test')->assertJsonPath('name', 'James Smith');
    $find($this->code)->assertJsonPath('found', true);
    $find('nobody@acme.test')->assertExactJson(['found' => false]);
    $find('5125550100')->assertExactJson(['found' => false]);

    // OK on the form sends the code; it wins over the link they came in on.
    $this->post('/join', joinForm(['referral' => $this->code]), ['X-Inertia' => 'true'])->assertStatus(409);
    expect(DB::connection(Connections::cell())->table('recruiting_join_applications')->value('sponsor_user_id'))->toBe($this->sponsor->id);
});

it('holds an agent from a state whose license records can\'t be read until the owner confirms the license (B1 hold)', function (): void {
    Notification::fake();
    $this->post("/join/{$this->code}", joinForm(['licence_number' => '01234567']), ['X-Inertia' => 'true'])->assertRedirect('/join/done?check=1');
    $nina = User::query()->where('email', 'nina@example.test')->sole();
    expect($nina->status)->toBe(UserStatus::Invited)->and($this->gateway->checkouts)->toBe([]);
    Notification::assertSentTo($this->owner, JoinMail::class, fn ($m): bool => str_contains($m->subject, 'License to confirm: Nina Ortiz'));
    $this->get('/join/done?check=1')->assertInertia(fn (Assert $p) => $p->component('public/join-done')->where('check', true));

    // The owner sees it on Recruiting and confirms it: Nina is emailed a link that goes on to payment.
    $this->actingAs($this->owner)->get('/recruiting')->assertInertia(fn (Assert $p) => $p->where('licences.0.name', 'Nina Ortiz')->where('licences.0.licence', 'TX 01234567'));
    $ulid = (string) DB::table('recruiting_join_applications')->where('user_id', $nina->id)->value('ulid');
    $this->actingAs($this->sponsor)->post("/recruiting/licences/{$ulid}", ['active' => true])->assertForbidden();
    $this->actingAs($this->owner)->post("/recruiting/licences/{$ulid}", ['active' => true])->assertRedirect();
    expect(DB::table('roster_credentials')->where('user_id', $nina->id)->value('verification_method'))->toBe('broker');
    $link = null;
    Notification::assertSentTo($nina, JoinMail::class, function ($m) use (&$link): bool {
        $link = $m->url;

        return str_contains($m->subject, 'confirmed your license');
    });
    auth()->logout();
    $this->get((string) $link)->assertRedirect('https://checkout.example/session/1');
    $this->get(str_replace('signature=', 'signature=x', (string) $link))->assertForbidden();
});

it('tells the agent when the owner can\'t confirm their license, and closes the application (B1 hold)', function (): void {
    Notification::fake();
    $this->post("/join/{$this->code}", joinForm(['licence_number' => '07654321']));
    $nina = User::query()->where('email', 'nina@example.test')->sole();
    $ulid = (string) DB::table('recruiting_join_applications')->where('user_id', $nina->id)->value('ulid');
    $this->actingAs($this->owner)->post("/recruiting/licences/{$ulid}", ['active' => false])->assertRedirect();
    expect($nina->fresh()->status)->toBe(UserStatus::Deactivated)
        ->and(DB::table('recruiting_join_applications')->where('ulid', $ulid)->value('status'))->toBe('refused');
    Notification::assertSentTo($nina, JoinMail::class, fn ($m): bool => str_contains($m->line, 'could not confirm an active TX real estate license'));
    $this->actingAs($this->owner)->post("/recruiting/licences/{$ulid}", ['active' => true])->assertSessionHasErrors('licence');
});

it('lets an agent who goes by another name join, keeping the license name as the legal name (broker feedback, Dec 2026)', function (): void {
    ServiceVerifier::load('TX', "License Type,License Number,Full Name,License Status,License Expiration Date\nSALE,0712345,\"ORTIZ, CATALINA\",Active,2028-01-31\n");
    $this->post("/join/{$this->code}", joinForm(['licence_number' => '0712345']))->assertSessionHasErrors('licence_number');
    $this->post("/join/{$this->code}", joinForm(['licence_number' => '0712345', 'other_name' => true]))->assertSessionHasNoErrors();
    expect(User::query()->where('email', 'nina@example.test')->sole())->first_name->toBe('Nina')->legal_name->toBe('Catalina Ortiz');
});

it('signs out the broker before a new agent joins on the same computer, and welcomes the agent once placed (QA 16 Dec B024, B033)', function (): void {
    Notification::fake();
    $this->actingAs($this->owner)->post("/join/{$this->code}", joinForm(), ['X-Inertia' => 'true'])->assertStatus(409);
    $this->assertGuest();
    $nina = User::query()->where('email', 'nina@example.test')->sole();
    app(SelfJoin::class)->place($nina->id);
    Notification::assertSentTo($nina, JoinMail::class, fn ($m): bool => str_contains($m->subject, 'Welcome to'));
});
