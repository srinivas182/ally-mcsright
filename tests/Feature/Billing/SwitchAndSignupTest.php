<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Billing\Catalogue;
use Modules\Billing\Credits\CreditLedger;
use Modules\Billing\Gateway\FakeGateway;
use Modules\Billing\Gateway\PaymentGateway;
use Modules\Billing\GoLive\GoLive;
use Modules\Billing\GoLive\GoLiveWeekMail;
use Modules\Billing\HealthCheck\HealthCopy;
use Modules\Billing\HealthCheck\HealthReportMail;
use Modules\Billing\Http\SignupWizardController;
use Modules\Billing\Models\AgentPlan;
use Modules\Billing\Models\Package;
use Modules\Billing\ProductFeatures;
use Modules\Billing\RefundMail;
use Modules\Billing\Signup\AddressDns;
use Modules\Billing\Signup\LicenceCheckedMail;
use Modules\Billing\Signup\LicenceToCheckMail;
use Modules\Billing\Signup\SignupProblemMail;
use Modules\Billing\Signup\SignupReminderMail;
use Modules\Billing\Signup\Signups;
use Modules\Core\Identity\Models\Invitation;
use Modules\Core\Identity\Notifications\InvitationNotification;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Enums\TenantStatus;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use Modules\Roster\Brokerage\BrokerageLicences;
use Modules\Roster\Verification\ServiceVerifier;
use Modules\Sites\Content\DemoSite;
use Modules\Sites\Models\Site;
use Modules\Sites\Models\SitePage;

const RA = 'http://app.rightally.io';

beforeEach(function (): void {
    Storage::fake('local');
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-06-01 15:00', 'UTC'));
    config(['core.hq_host' => 'app.rightally.io']);
    $this->artisan('tenants:bootstrap-hq');
    $this->hq = Tenant::query()->where('type', 'hq')->sole();
    $this->staff = app(TenantContext::class)->runAs($this->hq, fn () => User::factory()->hqStaff()->create());
    $this->gateway = new FakeGateway;
    app()->instance(PaymentGateway::class, $this->gateway);
    $this->package = Package::query()->create(['name' => 'Brokerage', 'monthly_cents' => 29_900, 'yearly_cents' => 299_000, 'ailly_conversations' => 500, 'features' => [], 'active' => true]);
});

function control(): Connection
{
    return DB::connection(Connections::control());
}

function signupEvent(string $id, string $type, string $signup, array $object = []): void
{
    $event = ['id' => $id, 'type' => $type, 'data' => ['object' => $object + ['subscription' => 'sub_1', 'customer' => 'cus_1',
        'metadata' => ['kind' => 'signup', 'signup' => $signup, 'package_id' => (string) test()->package->id, 'interval' => 'month', 'price_cents' => '29900']]]];
    test()->call('POST', RA.'/billing/webhook', [], [], [], ['HTTP_STRIPE_SIGNATURE' => 'fake-signature', 'CONTENT_TYPE' => 'application/json'], (string) json_encode($event))->assertOk();
}

function startSignup(array $over = []): string
{
    test()->post(RA.'/start', array_replace(['brokerage' => 'Oak Realty', 'slug' => 'oak-realty', 'owner_name' => 'Dana Smith', 'owner_email' => 'dana@oak.test', 'state' => 'TX',
        'agents' => 12, 'package' => test()->package->ulid, 'interval' => 'month', 'terms' => '1'], $over))->assertRedirect('https://checkout.example/session/'.count(test()->gateway->checkouts));

    return (string) control()->table('signups')->orderByDesc('id')->value('ulid');
}

it('has every Health Check word in English and Spanish, with a Spanish page search engines can find', function (): void {
    expect(HealthCopy::missing())->toBe([]);
    $this->get(RA.'/health-check/es')->assertOk()->assertSee('<html lang="es">', false)
        ->assertSee('<link rel="canonical" href="https://app.rightally.io/health-check/es">', false)
        ->assertSee('hreflang="en" href="https://app.rightally.io/health-check"', false)
        ->assertSee('Chequeo gratuito de su correduría')->assertSee('"@type":"FAQPage"', false);

    $this->post(RA.'/health-check', ['lang' => 'es', 'brokerage' => 'Roble Realty', 'contact_name' => 'Ana', 'email' => 'ana@roble.test', 'agents' => 5,
        'answers' => ['lead_reply' => 'minutes', 'file_check' => 'rarely', 'payout_days' => 'same_day', 'past_clients' => 'yes'], 'who_pays' => 'agents',
        'tools' => [['key' => 'skyslope', 'cost' => '200']]])->assertRedirect();
    Notification::assertSentOnDemand(HealthReportMail::class, fn (HealthReportMail $m): bool => $m->lang === 'es');
    $row = control()->table('health_checks')->sole();
    expect($row->lang)->toBe('es')->and((string) $row->scores)->toContain('Usted dijo: En menos de 5 minutos.');
});

it('wears the same header and footer as rightally.app on the sign-up and Health Check pages (SITE2)', function (): void {
    config(['marketing.hosts' => ['rightally.app']]);
    foreach (['/start', '/agents', '/health-check'] as $path) {
        $html = (string) $this->get(RA.$path)->assertOk()->getContent();
        expect($html)->toContain('<header class="top">')->toContain('<details class="lang">')->toContain('href="https://rightally.app/"')
            ->toContain('<footer class="site">')->toContain('href="https://rightally.app/privacy"')->toContain('href="https://rightally.app/login"')
            ->not->toContain('Right<span>Ally</span>');
    }
});

it('shows public prices with offer markup, checks the address, and sends the broker to payment', function (): void {
    $this->get(RA.'/start')->assertOk()->assertSee('$299')->assertSee('"@type":"Offer"', false)->assertSee('<meta name="robots" content="index, follow">', false);
    $this->getJson(RA.'/start/address?slug=oak-realty')->assertJson(['ok' => true, 'host' => 'oak-realty.rightally.site']); // DM1: the website address
    $this->getJson(RA.'/start/address?slug=www')->assertJson(['ok' => false]);

    $this->post(RA.'/start', ['brokerage' => 'Oak', 'slug' => 'oak', 'owner_name' => 'Dana', 'owner_email' => 'dana@oak.test', 'package' => $this->package->ulid, 'interval' => 'month'])
        ->assertSessionHasErrors('terms');
    $signup = startSignup();
    expect($this->gateway->checkouts[0])->toMatchArray(['email' => 'dana@oak.test', 'unitCents' => 29_900, 'interval' => 'month'])
        ->and($this->gateway->checkouts[0]['metadata'])->toMatchArray(['kind' => 'signup', 'signup' => $signup]);
    expect(Tenant::query()->where('slug', 'oak-realty')->exists())->toBeFalse(); // nothing before payment
    $this->get(RA.'/start/welcome/'.$signup)->assertOk()->assertSee('We are setting up Oak Realty')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    // While the payment is pending the address is held.
    $this->getJson(RA.'/start/address?slug=oak-realty')->assertJson(['ok' => false]);
});

it('creates the brokerage when the payment comes through, once, and its later payments keep the subscription', function (): void {
    $signup = startSignup();
    signupEvent('evt_1', 'checkout.session.completed', $signup);
    signupEvent('evt_1', 'checkout.session.completed', $signup); // the same event again
    signupEvent('evt_2', 'checkout.session.completed', $signup); // a second event for the same signup

    $tenant = Tenant::query()->where('slug', 'oak-realty')->sole();
    expect($tenant->name)->toBe('Oak Realty')->and((int) $tenant->getAttribute('billing_package_id'))->toBe($this->package->id)
        ->and(control()->table('signups')->where('ulid', $signup)->value('status'))->toBe('live')
        ->and(control()->table('billing_tenant_subscriptions')->where('tenant_id', $tenant->id)->value('status'))->toBe('active')
        ->and(control()->table('go_live_plans')->where('tenant_id', $tenant->id)->exists())->toBeTrue();
    app(TenantContext::class)->runAs($tenant, fn () => expect(Invitation::query()->where('email', 'dana@oak.test')->exists())->toBeTrue());
    $this->get(RA.'/start/welcome/'.$signup)->assertSee('Oak Realty is live')->assertSee('Welcome to the RightAlly family')->assertSee('Sunil')->assertSee('https://oak-realty.rightally.site')->assertSee('https://oak-realty.rightally.app/login', false);

    signupEvent('evt_3', 'invoice.payment_failed', $signup, ['subscription' => 'sub_1']);
    expect(control()->table('billing_tenant_subscriptions')->where('tenant_id', $tenant->id)->value('status'))->toBe('grace');
});

it('tells HQ when a paid signup cannot be created automatically', function (): void {
    $signup = startSignup(['slug' => 'pine-homes']);
    $this->onTenantHost('pine-homes'); // someone took the address in the meantime
    signupEvent('evt_9', 'checkout.session.completed', $signup);
    expect(control()->table('signups')->where('ulid', $signup)->value('status'))->toBe('failed');
    Notification::assertSentTo($this->staff, SignupProblemMail::class);
    $this->get(RA.'/start/welcome/'.$signup)->assertSee('Your payment is safe', false);
});

it('prefills signup from a Health Check report', function (): void {
    $r = $this->post(RA.'/health-check', ['brokerage' => 'Elm Street Realty', 'contact_name' => 'Lee Park', 'email' => 'lee@elm.test', 'agents' => 8, 'state' => 'FL',
        'answers' => ['lead_reply' => 'day', 'file_check' => 'rarely', 'payout_days' => 'week', 'past_clients' => 'no'], 'who_pays' => 'brokerage'])->assertRedirect();
    $token = (string) str((string) $r->headers->get('Location'))->afterLast('/');
    $this->get(RA.'/health-check/r/'.$token)->assertSee('/start?check='.$token, false);
    $this->get(RA.'/start?check='.$token)->assertSee('value="Elm Street Realty"', false)->assertSee('value="elm-street-realty"', false)->assertSee('value="lee@elm.test"', false);
});

it('shows the brokerage its switch center, the checks after the move and its go-live plan', function (): void {
    $tenant = $this->onTenantHost('acme');
    $owner = User::factory()->owner()->create(['last_login_at' => now()]);
    $agent = User::factory()->create();
    app(GoLive::class)->start($tenant);
    DB::connection(Connections::cell())->table('crm_contacts')->insert(['ulid' => (string) str()->ulid(), 'tenant_id' => $tenant->id, 'first_name' => 'Maria', 'emails' => '[]', 'phones' => '[]',
        'origin' => 'company', 'source' => 'other', 'lifecycle' => 'lead', 'sms_opt_out_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

    $this->actingAs($agent)->get('/switch')->assertForbidden();
    $this->actingAs($owner)->get('/switch')->assertOk()->assertInertia(fn (Assert $page) => $page->component('switch/index')
        ->where('overview.people.total', 1)
        ->where('overview.checks', fn ($checks): bool => collect($checks)->firstWhere('key', 'owners')['ok'] === false
            && collect($checks)->firstWhere('key', 'routing')['ok'] === false
            && str_contains(collect($checks)->firstWhere('key', 'opt_outs')['detail'], '1 people'))
        ->where('overview.people.apps', fn ($apps): bool => collect($apps)->pluck('key')->contains('follow_up_boss'))
        ->where('plan.steps', fn ($steps): bool => collect($steps)->firstWhere('key', 'signed_in')['done'] === true
            && collect($steps)->firstWhere('key', 'people')['done'] === true && collect($steps)->firstWhere('key', 'agents_invited')['done'] === true
            && collect($steps)->firstWhere('key', 'first_close')['done'] === false));

    $this->travel(10)->days();
    $plan = app(GoLive::class)->plan();
    expect($plan['day'])->toBe(11)->and(collect($plan['steps'])->firstWhere('key', 'routing')['late'])->toBeTrue();
});

it('gives HQ a go-live board with late steps and coaches, and emails owners weekly', function (): void {
    $tenant = $this->onTenantHost('acme');
    $owner = User::factory()->owner()->create();
    app(GoLive::class)->start($tenant);
    $this->travel(8)->days();

    $this->actingAs($this->staff)->get(RA.'/hq/go-live')->assertOk()->assertInertia(fn (Assert $page) => $page->component('hq/go-live')
        ->where('plans.0.name', $tenant->name)->where('plans.0.day', 9)->where('plans.0.late', fn ($late): bool => collect($late)->contains('Bring your people')));
    $this->actingAs($this->staff)->post(RA."/hq/go-live/{$tenant->ulid}/coach", ['name' => 'Sam Rivera', 'email' => 'sam@rightally.test'])->assertRedirect();
    expect(control()->table('go_live_plans')->where('tenant_id', $tenant->id)->value('coach_name'))->toBe('Sam Rivera');

    $this->artisan('billing:go-live-weekly')->assertSuccessful();
    $this->artisan('billing:go-live-weekly')->assertSuccessful(); // not twice in a week
    Notification::assertSentToTimes($owner, GoLiveWeekMail::class, 1);
    Notification::assertSentTo($owner, GoLiveWeekMail::class, fn (GoLiveWeekMail $m): bool => $m->coach === 'Sam Rivera' && $m->url === 'https://acme.rightally.app/switch');
});

it('checks the address while typing, suggests a free one, and keeps it for the same person starting again (SU1)', function (): void {
    startSignup();
    $this->getJson(RA.'/start/address?slug=oak-realty')->assertJson(['ok' => false, 'suggestion' => 'oak-realty-2']);
    $this->getJson(RA.'/start/address?slug=oak-realty&email=dana@oak.test')->assertJson(['ok' => true]); // their own unpaid signup

    // Starting again (for example after cancelling the payment) replaces the unpaid signup and keeps the address.
    startSignup();
    expect(control()->table('signups')->orderBy('id')->pluck('status')->all())->toBe(['replaced', 'pending']);
});

it('offers only the states RightAlly works in, as a list, and packages as cards with a yearly price (SU1)', function (): void {
    control()->table('idx_states')->update(['enabled' => false]);
    control()->table('idx_states')->where('code', 'TX')->update(['enabled' => true]);
    $html = (string) $this->get(RA.'/start')->assertOk()->getContent();
    expect($html)->toContain('<select name="state"')->toContain('<option value="TX"')->not->toContain('<option value="CA"');
    signupStep1();
    $html = (string) $this->get(RA.'/start?step=2')->assertOk()->getContent();
    expect($html)->toContain('class="plan"')->toContain('data-year="299000"')->toContain('id="pay-today"')->toContain('Save up to');
});

it('reminds people who did not pay, an hour and a day later, with a link that fills the form back in (SU1)', function (): void {
    $signup = startSignup();
    $this->artisan('signups:remind')->expectsOutputToContain('0 reminder(s) sent');

    $this->travel(61)->minutes();
    $this->artisan('signups:remind')->expectsOutputToContain('1 reminder(s) sent');
    $this->artisan('signups:remind')->expectsOutputToContain('0 reminder(s) sent'); // not twice
    $mail = null;
    Notification::assertSentOnDemand(SignupReminderMail::class, function (SignupReminderMail $m) use (&$mail): bool {
        $mail = $m;

        return true;
    });
    $this->flushSession();
    $this->get($mail->resumeUrl)->assertRedirect('/start?step=4&back=1'); // back at the step they stopped
    $this->get(RA.'/start?step=1&back=1')->assertOk()->assertSee('Welcome back')->assertSee('value="Oak Realty"', false)->assertSee('value="oak-realty"', false);
    $this->flushSession();
    $this->get(RA.'/start?resume='.$signup)->assertOk()->assertDontSee('value="Oak Realty"', false); // only with the signed link

    $this->travel(1)->days();
    $this->artisan('signups:remind')->expectsOutputToContain('1 reminder(s) sent');
    $this->travel(2)->days();
    $this->artisan('signups:remind')->expectsOutputToContain('0 reminder(s) sent'); // two at most

    // "Stop these emails" works, and HQ can still send one by hand.
    $this->get($mail->stopUrl)->assertOk()->assertSee('won');
    expect((bool) control()->table('signups')->where('ulid', $signup)->value('no_reminders'))->toBeTrue();
});

it('sends no reminder once the person has paid (SU1)', function (): void {
    $signup = startSignup();
    signupEvent('evt_paid', 'checkout.session.completed', $signup);
    $this->travel(2)->hours();
    $this->artisan('signups:remind')->expectsOutputToContain('0 reminder(s) sent');
});

it('lists sign-ups for HQ with where each stopped, and sends a reminder on request (SU1)', function (): void {
    $signup = startSignup();
    $this->actingAs($this->staff)->get(RA.'/hq/signups')->assertOk()->assertInertia(fn (Assert $p) => $p->component('hq/signups')
        ->where('status', 'unfinished')->where('counts.unfinished', 1)->where('signups.0.brokerage', 'Oak Realty')->where('signups.0.price_cents', 29_900)
        ->where('signups.0.stopped', 'At the payment page')
        ->where('signups.0.resume_url', fn ($u): bool => str_contains((string) $u, 'resume='.$signup)));
    $this->actingAs($this->staff)->post(RA.'/hq/signups/'.$signup.'/remind')->assertRedirect();
    Notification::assertSentOnDemandTimes(SignupReminderMail::class, 1);

    $this->actingAs($this->staff)->get(RA.'/hq/dashboard')->assertInertia(fn (Assert $p) => $p->where('attention', fn ($a): bool => collect($a)->pluck('label')->doesntContain('Sign-ups not finished (not paid)')));
    $this->travel(2)->hours();
    Cache::flush();
    $this->actingAs($this->staff)->get(RA.'/hq/dashboard')->assertInertia(fn (Assert $p) => $p->where('attention', fn ($a): bool => collect($a)->pluck('label')->contains('Sign-ups not finished (not paid)')));
});

function signupStep1(array $over = []): void
{
    test()->post(RA.'/start/step/about', array_replace(['brokerage' => 'Oak Realty', 'slug' => 'oak-realty', 'owner_name' => 'Dana Smith', 'owner_email' => 'dana@oak.test',
        'state' => 'TX', 'agents' => 12, 'phone' => '(713) 555-0142', 'licence_states' => ['TX'], 'licence_numbers' => ['TX' => 'test']], $over))->assertRedirect('/start?step=2#signup');
}

it('signs up in four saved steps, and HQ sees where someone stopped (SU2)', function (): void {
    // Later steps are not reachable before step 1.
    $this->get(RA.'/start?step=3')->assertOk()->assertSee('name="brokerage"', false)->assertDontSee('name="template"', false);
    signupStep1();
    $signup = control()->table('signups')->sole();
    expect($signup)->status->toBe('draft')->step->toBe(2)->package_id->toBeNull();
    $this->actingAs($this->staff)->get(RA.'/hq/signups')->assertInertia(fn (Assert $p) => $p->where('signups.0.stopped', 'Stopped at step 2: Package'));
    auth()->logout();

    $this->post(RA.'/start/step/package', ['package' => $this->package->ulid, 'interval' => 'year'])->assertRedirect('/start?step=3#signup');
    // LP1: no MLS board, so the landing page designs.
    $this->get(RA.'/start?step=3')->assertOk()->assertSee('Choose your website design')->assertSee('value="signature"', false)->assertDontSee('value="aurum"', false)
        ->assertSee('/start/designs/legacy', false)->assertSee('professional landing page');
    $this->post(RA.'/start/step/design', ['template' => 'nope'])->assertSessionHasErrors('template');
    $this->post(RA.'/start/step/design', ['template' => 'estate'])->assertSessionHasErrors('template'); // a full website needs a board
    $this->post(RA.'/start/step/design', ['template' => 'legacy'])->assertRedirect('/start?step=4#signup');
    $this->get(RA.'/start?step=4')->assertOk()->assertSee('Review and pay')->assertSee('Landing page: Legacy')->assertSee('Texas test')->assertSee('$2,990 a year')->assertSee('oak-realty.rightally.site');

    $this->post(RA.'/start', [])->assertSessionHasErrors('terms');
    $this->post(RA.'/start', ['terms' => '1'])->assertRedirect('https://checkout.example/session/1');
    expect(control()->table('signups')->sole())->status->toBe('pending')->template->toBe('legacy')
        ->and($this->gateway->checkouts[0])->toMatchArray(['email' => 'dana@oak.test', 'unitCents' => 299_000, 'interval' => 'year']);

    // Going back to change something keeps the rest.
    $this->get(RA.'/start?step=1')->assertOk()->assertSee('value="oak-realty"', false);
});

it('puts the new website live in the chosen design the moment they pay (SU2)', function (): void {
    signupStep1();
    $this->post(RA.'/start/step/package', ['package' => $this->package->ulid, 'interval' => 'month']);
    $this->post(RA.'/start/step/design', ['template' => 'signature']);
    $this->post(RA.'/start', ['terms' => '1']);
    $signup = (string) control()->table('signups')->value('ulid');
    signupEvent('evt_paid', 'checkout.session.completed', $signup);

    $tenant = Tenant::query()->where('slug', 'oak-realty')->sole();
    $site = app(TenantContext::class)->runAs($tenant, fn () => Site::query()->where('kind', 'brokerage')->sole());
    expect($site)->template->toBe('signature')->status->toBe('live')
        ->and($site->info['name'])->toBe('Oak Realty')->and($site->info['phone'])->toBe('(713) 555-0142') // FT1: in the header and footer
        // LP1: a landing page: Home, About, Join us (AG8) and Contact, no home search.
        ->and(app(TenantContext::class)->runAs($tenant, fn () => SitePage::query()->where('site_id', $site->id)->orderBy('position')->pluck('path')->all()))->toBe(['/', '/about', '/join-us', '/contact']);

    // WS1: the welcome email gives the website's address too, apart from the back office's.
    Notification::assertSentOnDemand(InvitationNotification::class, function (InvitationNotification $n): bool {
        $mail = implode(' ', $n->toMail(new AnonymousNotifiable)->outroLines);

        return $n->websiteHost === 'oak-realty.rightally.site' && $n->websiteLive && $n->officeHost !== $n->websiteHost
            && str_contains($mail, 'https://oak-realty.rightally.site') && str_contains($mail, 'It is live now');
    });
});

it('shows each design with made-up content for choosing, never indexed (SU2)', function (): void {
    $this->get(RA.'/start/designs/aurum?name=Oak+Realty&area=Austin')->assertOk()->assertSee('Oak Realty')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    $this->get(RA.'/start/designs/nope')->assertNotFound();
});

it('needs an active license checked in the state\'s records, and offers boards under each license state (LV1, LP1)', function (): void {
    control()->table('idx_states')->whereIn('code', ['TX', 'FL'])->update(['enabled' => true]);
    control()->table('idx_boards')->update(['visibility' => 'private']);
    control()->table('idx_boards')->where('code', 'HAR')->update(['visibility' => 'public', 'monthly_fee_cents' => 12_900, 'region' => 'Greater Houston']);
    $har = (string) control()->table('idx_boards')->where('code', 'HAR')->value('ulid');
    ServiceVerifier::load('TX', "License Number,Last Name,Full Name,License Status,Expiration Date\n0654321,Smith,Dana Smith,Active,2028-01-31\n0777777,Jones,Pat Jones,Expired,2025-01-31\n0888888,Ray,Sam Ray,Suspended,2028-01-31\n");

    $page = (string) $this->get(RA.'/start')->assertOk()->getContent();
    expect($page)->toContain('Your real estate license')->toContain('name="licence_states[]" data-idx-state value="TX"')
        ->toContain('name="licence_states[]" data-idx-state value="FL"') // licensed in Florida: offered, with a landing page until a board is there
        ->toContain('name="licence_numbers[TX]"')->toContain('connect to an MLS board in Florida yet');

    $base = ['brokerage' => 'Oak Realty', 'slug' => 'oak-realty', 'owner_name' => 'Dana Smith', 'owner_email' => 'dana@oak.test', 'state' => 'TX', 'phone' => '(713) 555-0142'];
    $this->post(RA.'/start/step/about', $base)->assertSessionHasErrors('licence_states');
    $this->post(RA.'/start/step/about', $base + ['licence_states' => ['TX']])->assertSessionHasErrors(['licence_numbers.TX' => 'Type your Texas license number.']);
    // B1: no active license, no sign-up: not found, suspended and expired all stop here, with what to do.
    $this->post(RA.'/start/step/about', $base + ['licence_states' => ['TX'], 'licence_numbers' => ['TX' => '0123999']])
        ->assertSessionHasErrors(['licence_numbers.TX' => 'We could not find Texas license 0123999 in the state\'s records. An active real estate license is required to sign up. Check the number on your license (a license issued in the last few days can take a day to appear), or contact us if the state\'s records are wrong.']);
    $this->post(RA.'/start/step/about', $base + ['licence_states' => ['TX'], 'licence_numbers' => ['TX' => '888888']])
        ->assertSessionHasErrors(['licence_numbers.TX' => 'The state\'s records show Texas license 888888 as suspended. An active real estate license is required to sign up. Check the number on your license, or contact us if the state\'s records are wrong.']);
    $this->post(RA.'/start/step/about', $base + ['licence_states' => ['TX'], 'licence_numbers' => ['TX' => '777777'], 'licence_continue' => ['TX' => '1'], 'licence_new' => ['TX' => '1']])
        ->assertSessionHasErrors('licence_numbers.TX'); // the old "continue without a license" answers change nothing
    expect(control()->table('signups')->count())->toBe(0);
    $this->from(RA.'/start?step=1')->followingRedirects()->post(RA.'/start/step/about', $base + ['licence_states' => ['TX'], 'licence_numbers' => ['TX' => '0123999']])
        ->assertDontSee('Continue without a license?', false)->assertSee('An active real estate license is required to sign up');
    // Florida's records are not loaded here: let through, marked for HQ to check.
    signupStep1(['licence_states' => ['TX', 'FL'], 'licence_numbers' => ['TX' => '0654321', 'FL' => 'SL3456789'], 'boards' => [$har, $har]]);
    $row = control()->table('signups')->sole();
    expect(json_decode((string) $row->idx_boards, true))->toBe([$har])
        ->and(collect(json_decode((string) $row->licences, true))->pluck('status', 'state')->all())->toBe(['TX' => 'active', 'FL' => 'unchecked']);

    // With a board: the full website designs, talking about where the board is.
    $this->post(RA.'/start/step/package', ['package' => $this->package->ulid, 'interval' => 'month']);
    $this->get(RA.'/start?step=3')->assertOk()->assertSee('value="aurum"', false)->assertDontSee('value="signature"', false)
        ->assertSee('Find your place in Greater Houston');
    $this->actingAs($this->staff)->get(RA.'/hq/signups')->assertInertia(fn (Assert $p) => $p->where('signups.0.licences.0.status', 'Confirmed active')
        ->where('signups.0.licences.1.status', 'Check by hand')->where('signups.0.licences.1.review', true));
});

it('opens design previews on the demo website in the chosen board\'s state, and keeps its address for it (TP4)', function (): void {
    app(DemoSite::class)->install();
    control()->table('idx_states')->where('code', 'TX')->update(['enabled' => true]);
    control()->table('idx_boards')->where('code', 'HAR')->update(['visibility' => 'public', 'monthly_fee_cents' => 12_900, 'region' => 'Greater Houston']);
    $har = (string) control()->table('idx_boards')->where('code', 'HAR')->value('ulid');
    signupStep1(['brokerage' => 'Oak Realty', 'state' => 'FL', 'licence_states' => ['TX'], 'boards' => [$har]]);
    $this->post(RA.'/start/step/package', ['package' => $this->package->ulid, 'interval' => 'month']);
    $this->get(RA.'/start?step=3')->assertOk()->assertSee('https://demo.rightally.site/?design=aurum&amp;name=Oak+Realty&amp;area=Greater+Houston&amp;state=TX', false);

    $this->getJson(RA.'/start/address?slug=demo')->assertJson(['ok' => false, 'message' => 'This address is reserved. Please choose another.']);
});

it('sends the owner\'s sign-in email again from the welcome page and from HQ, and shows progress while setting up (QW1)', function (): void {
    $signup = startSignup();
    $this->get(RA.'/start/welcome/'.$signup)->assertSee('Confirming your payment')->assertSee('Emailing you a link to set your password');
    signupEvent('evt_1', 'checkout.session.completed', $signup);
    $tenant = Tenant::query()->where('slug', 'oak-realty')->sole();
    $hash = fn (): string => (string) app(TenantContext::class)->runAs($tenant, fn () => Invitation::query()->where('email', 'dana@oak.test')->value('token_hash'));
    $first = $hash();

    $this->get(RA.'/start/welcome/'.$signup)->assertSee('Send it again');
    $this->post(RA.'/start/welcome/'.$signup.'/resend')->assertRedirect(RA.'/start/welcome/'.$signup);
    expect($hash())->not->toBe($first);
    $this->get(RA.'/start/welcome/'.$signup)->assertSee('we have sent it again', false);

    $second = $hash();
    $this->actingAs($this->staff)->get(RA.'/hq/signups?status=live')->assertInertia(fn (Assert $p) => $p->where('signups.0.can_resend', true));
    $this->actingAs($this->staff)->post(RA.'/hq/signups/'.$signup.'/resend')->assertRedirect();
    expect($hash())->not->toBe($second);
});

it('lets HQ correct the owner\'s email and sends the sign-in email to the new address (EM1)', function (): void {
    $signup = startSignup();
    $as = fn () => $this->actingAs($this->staff)->withSession(['auth.password_confirmed_at' => time()]);
    // Before payment: only the sign-up changes.
    $as()->post(RA.'/hq/signups/'.$signup.'/email', ['email' => 'Dana@Oak-Realty.test'])->assertRedirect();
    expect(control()->table('signups')->where('ulid', $signup)->value('owner_email'))->toBe('dana@oak-realty.test');

    signupEvent('evt_1', 'checkout.session.completed', $signup);
    $tenant = Tenant::query()->where('slug', 'oak-realty')->sole();
    $as()->post(RA.'/hq/signups/'.$signup.'/email', ['email' => 'not-an-email'])->assertSessionHasErrors('email');
    $as()->post(RA.'/hq/signups/'.$signup.'/email', ['email' => 'owner@oakrealty.test'])->assertRedirect();
    app(TenantContext::class)->runAs($tenant, function (): void {
        expect(Invitation::query()->where('email', 'owner@oakrealty.test')->whereNull('revoked_at')->exists())->toBeTrue()
            ->and(Invitation::query()->where('email', 'dana@oak-realty.test')->value('revoked_at'))->not->toBeNull();
    });
    expect(control()->table('signups')->where('ulid', $signup)->value('owner_email'))->toBe('owner@oakrealty.test');

    // It needs the HQ person's password.
    $this->flushSession();
    $this->actingAs($this->staff)->post(RA.'/hq/signups/'.$signup.'/email', ['email' => 'x@oak.test'])->assertRedirect();
    expect(control()->table('signups')->where('ulid', $signup)->value('owner_email'))->toBe('owner@oakrealty.test');
});

it('holds a sign-up whose license can\'t be checked automatically until HQ confirms it, and charges nothing before (B1)', function (): void {
    control()->table('idx_states')->whereIn('code', ['TX', 'FL'])->update(['enabled' => true]);
    signupStep1(['state' => 'FL', 'licence_states' => ['FL'], 'licence_numbers' => ['FL' => 'BK3456789']]); // Florida's records are not loaded here
    $this->get(RA.'/start?step=2')->assertSee('nothing is charged until we have confirmed your license');
    $this->post(RA.'/start/step/package', ['package' => $this->package->ulid, 'interval' => 'month']);
    $this->post(RA.'/start/step/design', ['template' => 'signature']);
    $signup = (string) control()->table('signups')->value('ulid');
    $this->post(RA.'/start', ['terms' => '1'])->assertRedirectContains('/start/welcome/'.$signup);
    expect($this->gateway->checkouts)->toBe([])->and(control()->table('signups')->value('status'))->toBe('check');
    $this->get(RA.'/start/welcome/'.$signup)->assertSee('We are confirming your license')->assertSee('Nothing charged yet');
    Notification::assertSentTo($this->staff, LicenceToCheckMail::class);

    $this->actingAs($this->staff)->get(RA.'/hq/signups?status=check')->assertInertia(fn (Assert $p) => $p->has('signups', 1)->where('signups.0.can_confirm_licence', true));
    $this->actingAs($this->staff)->post(RA.'/hq/signups/'.$signup.'/licence', ['active' => true])->assertRedirect();
    $row = control()->table('signups')->sole();
    expect($row->status)->toBe('draft')->and(json_decode((string) $row->licences, true)[0])->toMatchArray(['state' => 'FL', 'status' => 'active', 'method' => 'hq']);
    Notification::assertSentOnDemand(LicenceCheckedMail::class, fn ($n): bool => $n->finishUrl !== null && str_contains($n->finishUrl, 'resume='.$signup));
    // The finish link brings them back; paying now goes to the payment page.
    $this->post(RA.'/start', ['terms' => '1'])->assertRedirect('https://checkout.example/session/1');

    // Not active: the sign-up is closed and the owner told; nothing charged.
    $this->flushSession();
    signupStep1(['slug' => 'pine-realty', 'owner_email' => 'pat@pine.test', 'state' => 'FL', 'licence_states' => ['FL'], 'licence_numbers' => ['FL' => 'BK0000001']]);
    $this->post(RA.'/start/step/package', ['package' => $this->package->ulid, 'interval' => 'month']);
    $this->post(RA.'/start/step/design', ['template' => 'signature']);
    $this->post(RA.'/start', ['terms' => '1']);
    $pine = (string) control()->table('signups')->where('slug', 'pine-realty')->value('ulid');
    $this->actingAs($this->staff)->post(RA.'/hq/signups/'.$pine.'/licence', ['active' => false])->assertRedirect();
    expect(control()->table('signups')->where('ulid', $pine)->value('status'))->toBe('refused')->and($this->gateway->checkouts)->toHaveCount(1);
    $this->get(RA.'/start/welcome/'.$pine)->assertSee('We could not confirm your license');
});

it('keeps earlier attempts of someone who later paid out of "Started again", labeled under All (SU5)', function (): void {
    control()->table('signups')->insert([
        ['ulid' => (string) Str::ulid(), 'type' => 'brokerage', 'brokerage' => 'Old try', 'slug' => 'old-try', 'owner_name' => 'Dana', 'owner_email' => 'Dana@oak.test', 'status' => 'replaced', 'created_at' => now(), 'updated_at' => now()],
        ['ulid' => (string) Str::ulid(), 'type' => 'brokerage', 'brokerage' => 'Other try', 'slug' => 'other-try', 'owner_name' => 'Pat', 'owner_email' => 'pat@x.test', 'status' => 'replaced', 'created_at' => now(), 'updated_at' => now()],
        ['ulid' => (string) Str::ulid(), 'type' => 'brokerage', 'brokerage' => 'Oak', 'slug' => 'oak-paid', 'owner_name' => 'Dana', 'owner_email' => 'dana@oak.test', 'status' => 'live', 'created_at' => now(), 'updated_at' => now()],
    ]);
    $this->actingAs($this->staff)->get(RA.'/hq/signups?status=replaced')->assertInertia(fn (Assert $p) => $p->has('signups', 1)
        ->where('signups.0.email', 'pat@x.test')->where('counts.replaced', 1));
    $this->actingAs($this->staff)->get(RA.'/hq/signups?status=all')->assertInertia(fn (Assert $p) => $p->where('statuses.replaced_paid', 'Replaced by a paid sign-up')
        ->where('signups', fn ($rows): bool => collect($rows)->firstWhere('brokerage', 'Old try')['status'] === 'replaced_paid'));
});

it('signs up a solo agent with a license and an MLS board (FX10: "Continue" gave HTTP 500)', function (): void {
    control()->table('idx_states')->where('code', 'TX')->update(['enabled' => true]);
    control()->table('idx_boards')->where('code', 'HAR')->update(['visibility' => 'public', 'monthly_fee_cents' => 12_900, 'region' => 'Greater Houston']);
    $har = (string) control()->table('idx_boards')->where('code', 'HAR')->value('ulid');

    $this->post(RA.'/agents/step/about', ['name' => 'Test Agent', 'email' => 'agent@example.test', 'phone' => '(713) 555-0142', 'state' => 'TX', 'slug' => 'test-agent',
        'licence_states' => ['TX'], 'licence_numbers' => ['TX' => 'test'], 'boards' => [$har]])
        ->assertSessionHasNoErrors()->assertRedirect('/agents?step=2#signup');
    $row = control()->table('signups')->sole();
    expect($row->type)->toBe('solo')->and($row->slug)->toBe('test-agent')->and($row->phone)->toBe('(713) 555-0142')
        ->and(json_decode((string) $row->idx_boards, true))->toBe([$har]);
    // The shared fields are required for agents too.
    $this->post(RA.'/agents/step/about', ['name' => 'Test Agent', 'email' => 'agent@example.test', 'licence_states' => ['TX'], 'licence_numbers' => ['TX' => 'test']])
        ->assertSessionHasErrors(['phone', 'slug']);
});

it('keeps the plan picked on the pricing page through step 1, and step 2 opens (QA1 T008)', function (): void {
    // Before QA1 the chosen plan and the saved answers shared one session key, so step 1 wiped the plan and step 2
    // said "Please start with step 1".
    $this->get(RA.'/start?package='.$this->package->ulid)->assertOk();
    signupStep1();
    $this->get(RA.'/start?step=2')->assertOk()->assertDontSee('Please start with step 1')->assertSee('value="'.$this->package->ulid.'"', false);
    // Coming back through the pricing link again keeps the saved answers.
    $this->get(RA.'/start?package='.$this->package->ulid)->assertOk();
    $this->get(RA.'/start?step=1')->assertOk()->assertSee('value="oak-realty"', false);
});

it('shows each missing answer beside its field, and the address check is a valid pattern (QA1)', function (): void {
    $this->post(RA.'/start/step/about', [])->assertSessionHasErrors(['brokerage', 'owner_name', 'owner_email']);
    $page = $this->from(RA.'/start?step=1')->followingRedirects()->post(RA.'/start/step/about', [])->assertOk();
    $html = (string) $page->getContent();
    expect(substr_count($html, 'aria-invalid="true"'))->toBeGreaterThanOrEqual(3)
        ->and($html)->toContain('pattern="[a-z0-9\-]+"')->not->toContain('pattern="[a-z0-9-]+"');
});

it('takes the company\'s brokerage license too when the brokerage is a company, and gives the package\'s credits at once (B2, QA3)', function (): void {
    ServiceVerifier::load('TX', "License Number,Last Name,License Status,Expiration Date\n0654321,Smith,Active,2028-01-31\n9001234,,Active,2028-01-31\n");
    $this->package->forceFill(['included_credits' => 1_000])->save();
    $this->post(RA.'/start/step/about', ['brokerage' => 'Oak Realty', 'slug' => 'oak-realty', 'owner_name' => 'Dana Smith', 'owner_email' => 'dana@oak.test', 'state' => 'TX',
        'phone' => '(713) 555-0142', 'licence_states' => ['TX'], 'licence_numbers' => ['TX' => '0654321'], 'company' => 'yes'])
        ->assertSessionHasErrors(['company_numbers.TX' => 'Type your company\'s Texas brokerage license number.']);
    $this->post(RA.'/start/step/about', ['brokerage' => 'Oak Realty', 'slug' => 'oak-realty', 'owner_name' => 'Dana Smith', 'owner_email' => 'dana@oak.test', 'state' => 'TX',
        'phone' => '(713) 555-0142', 'licence_states' => ['TX'], 'licence_numbers' => ['TX' => '0654321'], 'company' => 'yes', 'company_numbers' => ['TX' => '9000000']])
        ->assertSessionHasErrors('company_numbers.TX');
    signupStep1(['licence_numbers' => ['TX' => '0654321'], 'company' => 'yes', 'company_numbers' => ['TX' => '9001234']]);
    expect(collect(json_decode((string) control()->table('signups')->value('licences'), true))->map(fn ($l) => [$l['number'], $l['kind'], $l['status']])->all())
        ->toBe([['0654321', 'broker', 'active'], ['9001234', 'company', 'active']]);
    $this->get(RA.'/start?step=1')->assertSee('name="company_numbers[TX]" value="9001234"', false);
    $this->post(RA.'/start/step/package', ['package' => $this->package->ulid, 'interval' => 'month']);
    $this->post(RA.'/start/step/design', ['template' => 'signature']);
    $this->post(RA.'/start', ['terms' => '1']);
    signupEvent('evt_b2', 'checkout.session.completed', (string) control()->table('signups')->value('ulid'));
    $tenant = Tenant::query()->where('slug', 'oak-realty')->sole();
    app(TenantContext::class)->runAs($tenant, function (): void {
        expect(collect(app(BrokerageLicences::class)->all())->map(fn ($l) => [$l['number'], $l['holder'], $l['status']])->sortBy(0)->values()->all())
            ->toBe([['0654321', 'Dana Smith', 'active'], ['9001234', 'Oak Realty', 'active']])
            ->and(Site::query()->where('kind', 'brokerage')->value('status'))->toBe('live')
            ->and(app(CreditLedger::class)->poolSummary()['available'])->toBe(1_000);
    });
});

it('does not offer an address that has its own DNS record somewhere else (Homerock, Dec 2026)', function (): void {
    config(['billing.signup_dns_check' => true]);
    app()->instance(AddressDns::class, new class extends AddressDns
    {
        protected function addresses(string $host): array
        {
            return str_starts_with($host, 'homerock.') ? ['165.232.141.103'] : ['104.21.40.226', '172.67.188.131'];
        }
    });
    $this->getJson(RA.'/start/address?slug=homerock')->assertJson(['ok' => false, 'message' => 'This address is already used by another website. Please choose another.', 'suggestion' => 'homerock-2']);
    $this->getJson(RA.'/start/address?slug=oakwood')->assertJson(['ok' => true]);
});

it('shows how many agents the state lists under the brokerage, and what their seats could bring in (B3)', function (): void {
    ServiceVerifier::load('TX', "License Type,License Number,Full Name,License Status,License Expiration Date,Related License Type,Related License Number\n"
        ."BRK,0654321,Dana Smith,Active,2028-01-31,BLLC,9001234\nBLLC,9001234,Oak Realty LLC,Active,2028-01-31,BRK,0654321\n"
        ."SALE,0700001,Ann Agent,Active,2028-01-31,BLLC,9001234\nSALE,0700002,Bob Agent,Active,2028-01-31,BLLC,9001234\nSALE,0700003,Cy Agent,Expired,2024-01-31,BLLC,9001234\n"
        ."SALE,0700004,Di Elsewhere,Active,2028-01-31,BRK,0111111\n");
    expect(ServiceVerifier::sponsored('TX', '9001234'))->toHaveCount(3); // Dana (the designated broker), Ann and Bob
    app(Catalogue::class)->saveTiers([['min_paying_agents' => 1, 'percent' => 20]]);
    AgentPlan::query()->create(['key' => 'basic', 'name' => 'Basic', 'list_cents' => 5_800, 'floor_cents' => 3_800, 'features' => [], 'sort' => 1, 'active' => true]);
    AgentPlan::query()->create(['key' => 'all_in', 'name' => 'All-in', 'list_cents' => 19_800, 'floor_cents' => 15_800, 'features' => [], 'sort' => 2, 'active' => true]);

    signupStep1(['licence_numbers' => ['TX' => '0654321'], 'company' => 'yes', 'company_numbers' => ['TX' => '9001234']]);
    // 2 agents (not the broker themselves) at the typical seat ($98, the middle price) × 20% = $39 a month.
    AgentPlan::query()->create(['key' => 'pro', 'name' => 'Pro', 'list_cents' => 13_800, 'floor_cents' => 9_800, 'features' => [], 'sort' => 2, 'active' => true]);
    // Only $39 of a $299 package: too little to say "your agents can pay for RightAlly", so no card (owner, Dec 2026).
    $this->get(RA.'/start?step=2')->assertOk()->assertDontSee('Your agents can pay for RightAlly', false);

    // 18 agents: $353 a month, more than half the package; shown, with what's left over.
    $rows = "License Type,License Number,Full Name,License Status,License Expiration Date,Related License Type,Related License Number\nBRK,0654321,Dana Smith,Active,2028-01-31,BLLC,9001234\n";
    foreach (range(1, 18) as $i) {
        $rows .= 'SALE,07'.str_pad((string) $i, 5, '0', STR_PAD_LEFT).',Agent '.$i.",Active,2028-01-31,BLLC,9001234\n";
    }
    ServiceVerifier::load('TX', $rows);
    $this->get(RA.'/start?step=2')->assertSee('Your agents can pay for RightAlly', false)->assertSee('active agents licensed under your brokerage', false)
        ->assertSee('typically $98 a month', false)->assertSee('$353<span>/mo</span>', false)
        ->assertSee('RightAlly costs you nothing, and earns you about $54 a month.', false)
        ->assertSee('You owe nothing for agents who don', false);
});

it('lets HQ upload a state\'s license list, which then checks sign-ups there automatically (B3)', function (): void {
    control()->table('idx_states')->where('code', 'LA')->update(['enabled' => true]);
    $this->actingAs($this->staff)->get(RA.'/hq/licence-data')->assertInertia(fn (Assert $p) => $p->component('hq/licence-data')
        ->where('states', fn ($s): bool => collect($s)->firstWhere('code', 'LA')['records'] === 0));
    $file = UploadedFile::fake()->createWithContent('la.txt', "LICENSE NUMBER\tNAME\tSTATUS\tEXPIRATION\n0995000017\tLane, Lee\tActive\t2028-03-31\n0995000018\tMoss, Max\tExpired\t2024-03-31\n");
    $this->actingAs($this->staff)->post(RA.'/hq/licence-data', ['state' => 'LA', 'file' => $file])->assertRedirect();
    expect(control()->table('licence_records')->where('state', 'LA')->count())->toBe(2);

    $this->flushSession();
    signupStep1(['state' => 'LA', 'owner_name' => 'Lee Lane', 'licence_states' => ['LA'], 'licence_numbers' => ['LA' => '995000017']]);
    expect(json_decode((string) control()->table('signups')->value('licences'), true)[0]['status'])->toBe('active');
    $this->post(RA.'/start/step/about', ['brokerage' => 'Moss Realty', 'slug' => 'moss', 'owner_name' => 'Max Moss', 'owner_email' => 'max@moss.test', 'phone' => '(504) 555-0100',
        'state' => 'LA', 'licence_states' => ['LA'], 'licence_numbers' => ['LA' => '0995000018']])->assertSessionHasErrors();
});

it('lets HQ reject and refund a paid brokerage: subscription stopped, payment refunded, account closed, owner told why', function (): void {
    $tenant = Tenant::factory()->create(['name' => 'Fake Realty', 'status' => 'active']);
    $ulid = (string) Str::ulid();
    control()->table('signups')->insert(['ulid' => $ulid, 'type' => 'brokerage', 'brokerage' => 'Fake Realty', 'slug' => 'fake-realty', 'owner_name' => 'Pat Fake',
        'owner_email' => 'pat@fake.test', 'status' => 'live', 'tenant_id' => $tenant->id, 'created_at' => now(), 'updated_at' => now()]);
    control()->table('billing_tenant_subscriptions')->insert(['tenant_id' => $tenant->id, 'package_id' => $this->package->id, 'interval' => 'month', 'status' => 'active', 'price_cents' => 29_900,
        'gateway_ref' => 'sub_fake', 'created_at' => now(), 'updated_at' => now()]);
    $this->gateway->lastPaid['sub_fake'] = 29_900;

    $this->actingAs($this->staff)->get(RA.'/hq/signups?status=all')->assertInertia(fn (Assert $p) => $p->where('signups', fn ($rows): bool => collect($rows)->firstWhere('brokerage', 'Fake Realty')['can_reject'] === true));
    $this->actingAs($this->staff)->withSession(['auth.password_confirmed_at' => time()])->post(RA."/hq/signups/{$ulid}/reject-refund", ['reason' => 'x'])->assertSessionHasErrors('reason');
    $this->actingAs($this->staff)->withSession(['auth.password_confirmed_at' => time()])->post(RA."/hq/signups/{$ulid}/reject-refund", ['reason' => 'The license belongs to someone else'])->assertRedirect();

    expect($this->gateway->refunds)->toBe([['subscription' => 'sub_fake', 'cents' => 29_900]])->and($this->gateway->ended)->toContain('sub_fake')
        ->and($tenant->fresh()->status->value)->toBe('suspended')
        ->and(control()->table('signups')->where('ulid', $ulid)->value('status'))->toBe('refused')
        ->and(control()->table('billing_tenant_subscriptions')->where('tenant_id', $tenant->id)->value('status'))->toBe('ended');
    Notification::assertSentOnDemand(RefundMail::class, fn ($m, $c, $n): bool => $n->routes['mail'] === 'pat@fake.test' && str_contains($m->line, 'refunded $299.00')
        && str_contains($m->line, 'The license belongs to someone else'));
});

it('signs a firm up only by its designated broker, and only under the name on its company license (Dec 2026)', function (): void {
    ServiceVerifier::load('TX', "License Type,License Number,Full Name,License Status,License Expiration Date,Related License Type,Related License Number\n"
        ."BRK,0654321,\"SMITH, DANA\",Active,2028-01-31,BLLC,9001234\nBLLC,9001234,LONE STAR HOME GROUP LLC,Active,2028-01-31,BRK,0654321\n"
        ."BRK,0555555,\"JONES, JOHN\",Active,2028-01-31,,\nBLLC,9005555,PINE HOMES LLC,Active,2028-01-31,BRK,0555555\n");
    $about = fn (string $brokerage, string $company) => $this->post(RA.'/start/step/about', ['brokerage' => $brokerage, 'slug' => 'oak-realty', 'owner_name' => 'Dana Smith',
        'owner_email' => 'dana@oak.test', 'state' => 'TX', 'agents' => 12, 'phone' => '(713) 555-0142', 'licence_states' => ['TX'], 'licence_numbers' => ['TX' => '0654321'],
        'company' => 'yes', 'company_numbers' => ['TX' => $company]]);
    $about('Pine Homes', '9005555')->assertSessionHasErrors(['company_numbers.TX' => 'Texas company license 9005555 lists a different designated broker in the state\'s records (license 555555), not your license 0654321. Only the firm\'s designated broker can sign the firm up. If you became its designated broker recently, contact us.']);
    $about('Oak Realty', '9001234')->assertSessionHasErrors(['company_numbers.TX' => 'Texas company license 9001234 is issued to Lone Star Home Group LLC. Your brokerage name must be the name on your company license. You can show a different name on your website later.']);
    $about('Lone Star Home Group', '9001234')->assertSessionHasNoErrors();

    // The live check on the form.
    $this->getJson(RA.'/licence-name?kind=firm&state=TX&number=9001234')->assertExactJson(['found' => true, 'name' => 'Lone Star Home Group LLC']);
});

it('says why an address can\'t be used (owner, Dec 2026)', function (): void {
    config(['billing.signup_dns_check' => false]);
    control()->table('signups')->insert(['ulid' => (string) Str::ulid(), 'type' => 'brokerage', 'status' => 'draft', 'brokerage' => 'Elm', 'slug' => 'elm-realty',
        'owner_name' => 'Al Elm', 'owner_email' => 'al@elm.test', 'created_at' => now(), 'updated_at' => now()]);
    expect(Signups::slugProblem('elm-realty', 'someone@else.test'))->toStartWith('Someone started signing up with this address in the last hour.')
        ->and(Signups::slugProblem('elm-realty', 'al@elm.test'))->toBeNull();
    $this->travel(61)->minutes();
    expect(Signups::slugProblem('elm-realty', 'someone@else.test'))->toBeNull();

    Tenant::factory()->create(['slug' => 'gone-realty', 'status' => TenantStatus::Closed]);
    expect(Signups::slugProblem('gone-realty'))->toBe('A closed brokerage still holds this address. Choose another, or ask us to free it.');
});

it('keeps your own address when you go back, needs a state and a real US phone, and shows the package with its seats (QA 15 Dec)', function (): void {
    signupStep1();
    // Lakshmi B002, Deeksha B007/B011, Dinakar BUG-004: going Back (or "Change") never blocks this browser's own address,
    // even before the email field is read; someone else's browser is still told it is held.
    $this->getJson(RA.'/start/address?slug=oak-realty')->assertJson(['ok' => true]);
    $this->getJson(RA.'/start/address?slug=oak-realty&email=other@x.test')->assertJson(['ok' => true]);
    $this->flushSession();
    $this->getJson(RA.'/start/address?slug=oak-realty')->assertJson(['ok' => false]);

    $base = ['brokerage' => 'Elm Realty', 'slug' => 'elm-realty', 'owner_name' => 'Dana Smith', 'owner_email' => 'dana@elm.test', 'licence_states' => ['TX'], 'licence_numbers' => ['TX' => 'test']];
    // Deeksha B009, B010.
    $this->post(RA.'/start/step/about', $base + ['phone' => '(713) 555-0142'])->assertSessionHasErrors(['state' => 'Choose your state.']);
    foreach (['123', '11111', '(555) 012-3456', '(113) 555-0142'] as $bad) {
        $this->post(RA.'/start/step/about', $base + ['state' => 'TX', 'phone' => $bad])->assertSessionHasErrors(['phone' => 'Type a 10-digit US phone number, for example (713) 555-0142.']);
    }
    expect(SignupWizardController::usPhone('+1 713-555-0142'))->toBeTrue();

    // Lakshmi B003: the brokerage name is the whole name on the company license, endings like LLC aside.
    expect(ServiceVerifier::sameFirm('HomeRock', 'Homerock Realty LLC'))->toBeFalse()
        ->and(ServiceVerifier::sameFirm('Homerock Realty', 'HOMEROCK REALTY, L.L.C.'))->toBeTrue()
        ->and(ServiceVerifier::sameFirm('Lone Star Homes', 'Lone Star Homes Realty LLC'))->toBeFalse();

    // Lakshmi B009: no internal codes in what people read.
    expect(ProductFeatures::all()['content.blog'])->toBe('AI blog writer');
});

it('keeps the alias tick and Yearly on Back, and refuses an email that already runs an active brokerage (QA 17 Dec B050, B051)', function (): void {
    signupStep1(['other_name' => '1']);
    $this->post(RA.'/start/step/package', ['package' => $this->package->ulid, 'interval' => 'year', 'back' => '1'])->assertRedirect('/start?step=1#signup');
    expect(control()->table('signups')->sole()->interval)->toBe('year');
    $this->get(RA.'/start?step=1')->assertOk()->assertSee('name="other_name" value="1" checked', false);
    $this->get(RA.'/start?step=2')->assertOk()->assertSee('name="interval" value="year" checked', false);

    $acme = Tenant::query()->where('status', 'active')->where('type', '!=', 'hq')->first() ?? $this->onTenantHost('acme');
    app(TenantContext::class)->runAs($acme, fn () => User::factory()->owner()->create(['email' => 'busy@owner.test']));
    $this->post(RA.'/start/step/about', ['brokerage' => 'Elm Realty', 'slug' => 'elm-realty', 'owner_name' => 'Dana Smith', 'owner_email' => 'Busy@Owner.test',
        'state' => 'TX', 'agents' => 3, 'phone' => '(713) 555-0142', 'licence_states' => ['TX'], 'licence_numbers' => ['TX' => 'test']])->assertSessionHasErrors('owner_email');
});

it('names the empty sign-up fields in plain words, never "slug" (Story 0)', function (): void {
    $this->post(RA.'/start/step/about', [])->assertSessionHasErrors([
        'slug' => 'The website address field is required.',
        'brokerage' => 'The brokerage name field is required.',
        'owner_email' => "The owner's email field is required.",
    ]);
});
