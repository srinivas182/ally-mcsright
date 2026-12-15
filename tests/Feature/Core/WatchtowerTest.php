<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\AI\Models\AiFeatureRoute;
use Modules\AI\Models\AiModel;
use Modules\AI\Providers\ProviderRegistry;
use Modules\Core\Services\OutsideServices;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use Modules\Core\Watchtower\Analyst;
use Modules\Core\Watchtower\GitHubIssues;
use Modules\Core\Watchtower\Incident;
use Modules\Core\Watchtower\Mail\IncidentMail;
use Modules\Core\Watchtower\Mail\WatchtowerReportMail;
use Modules\Core\Watchtower\Recorder;
use Modules\Core\Watchtower\Settings;
use Modules\Core\Watchtower\Signal;
use Tests\Fixtures\FakeAiProvider;

/*
| OB1 (specs/core/20): Watchtower — problems grouped and masked, emailed once with a fix request, explained by the AI,
| downtime from the uptime checker, browser errors, Sentry when HQ switches it on, and every part switchable by HQ.
*/

const WT = 'http://app.rightally.io';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 15:00', 'UTC'));
    config(['core.hq_host' => 'app.rightally.io', 'core.release' => 'v1.4.0']);
    $this->artisan('tenants:bootstrap-hq');
    $this->staff = app(TenantContext::class)->runAs(Tenant::query()->where('type', 'hq')->sole(), fn () => User::factory()->hqStaff()->create());
    Settings::forget();
    Settings::save(['recipients' => ['dev@rightally.test'], 'alerts' => true, 'digest' => true, 'ai' => false, 'ai_daily_cap' => 30, 'browser_errors' => true, 'slow_pages' => true], null);
    Notification::fake();
});

function wtHigh(string $message = 'Payout failed for jane@acme.test', string $where = 'POST payouts/{payout}/send'): ?Incident
{
    return app(Recorder::class)->record(Signal::fromThrowable(new RuntimeException($message), 'exception', $where, 'workspace'));
}

it('groups the same error into one problem, removes personal data and counts the brokerages hit', function (): void {
    $tenant = $this->onTenantHost('acme');
    app(TenantContext::class)->set($tenant);
    $boom = fn (string $m): RuntimeException => new RuntimeException($m); // the same place in the code
    report($boom('Deal 1001 not found for jane@acme.test at 555-201-7788'));
    report($boom('Deal 1002 not found for bob@acme.test at 555-201-9999'));

    $i = Incident::query()->sole();
    expect($i->occurrences)->toBe(2)->and($i->brokerages)->toBe(1)->and($i->first_release)->toBe('v1.4.0')
        ->and((string) $i->message)->toContain('[email]')->toContain('[number]')->not->toContain('jane')->not->toContain('555')
        ->and($i->file)->toStartWith('tests/');
});

it('emails a serious problem once, with the fix request attached, and again only when it comes back after a fix', function (): void {
    $i = wtHigh();
    expect($i?->severity)->toBe('high'); // payouts are where money moves
    $this->artisan('watchtower:check')->assertSuccessful();
    $this->artisan('watchtower:check')->assertSuccessful();
    Notification::assertSentOnDemandTimes(IncidentMail::class, 1);
    Notification::assertSentOnDemand(IncidentMail::class, function (IncidentMail $mail, array $channels, object $notifiable): bool {
        $message = $mail->toMail($notifiable);

        return $notifiable->routes['mail'] === ['dev@rightally.test'] && str_contains($mail->fixRequest, 'RightAlly fix request') && ! str_contains($mail->fixRequest, 'jane')
            && $message->rawAttachments[0]['name'] === 'fix-request-'.$mail->incident->reference().'.md';
    });

    $this->actingAs($this->staff)->post(WT.'/hq/watchtower/'.$i?->id, ['action' => 'fixed', 'fixed_in' => 'v1.4.1'])->assertSessionHasNoErrors();
    $this->travel(10)->minutes();
    wtHigh();
    expect($i?->fresh()?->status)->toBe('new')->and($i?->fresh()?->regressed_at)->not->toBeNull();
    $this->artisan('watchtower:check');
    Notification::assertSentOnDemandTimes(IncidentMail::class, 2);
});

it('lets HQ switch the emails and the daily report off, and keeps recording', function (): void {
    $this->actingAs($this->staff)->post(WT.'/hq/watchtower/settings', ['recipients' => ['dev@rightally.test', 'not-an-email'], 'alerts' => false, 'digest' => true, 'ai' => false,
        'ai_daily_cap' => 30, 'browser_errors' => true, 'slow_pages' => true])->assertSessionHasErrors('recipients.1');
    $this->actingAs($this->staff)->post(WT.'/hq/watchtower/settings', ['recipients' => ['dev@rightally.test'], 'alerts' => false, 'digest' => false, 'ai' => false,
        'ai_daily_cap' => 30, 'browser_errors' => true, 'slow_pages' => true])->assertSessionHasNoErrors();
    wtHigh();
    $this->artisan('watchtower:check');
    $this->artisan('watchtower:report')->expectsOutputToContain('Not sent');
    Notification::assertNothingSent();
    expect(Incident::query()->count())->toBe(1);

    Settings::save([...Settings::all(), 'digest' => true], null);
    $this->artisan('watchtower:report')->expectsOutputToContain('Report sent');
    Notification::assertSentOnDemand(WatchtowerReportMail::class);
});

it('has the AI find the root cause, raise the severity, and put it in the email, within the daily limit', function (): void {
    $model = AiModel::factory()->create(['capabilities' => ['chat']]);
    AiFeatureRoute::query()->create(['feature_key' => Analyst::FEATURE, 'primary_model_id' => $model->id, 'fallback_model_ids' => [], 'credit_action_key' => 'ai.x']);
    $ai = new FakeAiProvider;
    app(ProviderRegistry::class)->fake($model->provider->key, $ai);
    $ai->respond((string) json_encode(['summary' => 'Payouts stop for every agent of the brokerage.', 'cause' => 'The bank token expired in PayoutSender.php line 40.',
        'fix' => 'Refresh the token before sending; add a test with an expired token.', 'severity' => 'critical', 'confidence' => 'medium']));
    Settings::save([...Settings::all(), 'ai' => true, 'ai_daily_cap' => 1], null);

    $i = wtHigh();
    $this->artisan('watchtower:check')->assertSuccessful();
    $i = $i?->fresh();
    expect($i?->analysis['status'] ?? null)->toBe('done')->and($i?->severity)->toBe('critical')
        ->and(serialize($ai->requests[0]))->not->toContain('jane'); // personal data never reaches the AI
    Notification::assertSentOnDemand(IncidentMail::class, fn (IncidentMail $m): bool => str_contains($m->fixRequest, 'The bank token expired'));

    wtHigh('Commission split missing for deal', 'POST deals/{deal}/close');
    $this->artisan('watchtower:check');
    expect(Incident::query()->where('title', 'like', '%Commission split%')->sole()->analysis)->toBeNull(); // the daily limit of 1 is used
});

it('records downtime from the uptime checker and emails what it saw when it is back', function (): void {
    $this->post(WT.'/webhooks/uptime/'.str_repeat('a', 40), ['monitor' => 'app', 'status' => 'down'])->assertNotFound(); // no address made yet
    $this->actingAs($this->staff)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])->post(WT.'/hq/watchtower/uptime-address')->assertRedirect();
    $token = Settings::uptimeToken();
    expect($token)->toHaveLength(40);

    $this->post(WT.'/webhooks/uptime/'.$token, ['data' => ['attributes' => ['name' => 'RightAlly app', 'cause' => 'Status 502', 'started_at' => now()->toIso8601String()]]])->assertNoContent();
    wtHigh('Database went away', 'GET dashboard');
    $this->travel(12)->minutes();
    $this->post(WT.'/webhooks/uptime/'.$token, ['monitorFriendlyName' => 'RightAlly app', 'alertType' => '2', 'alertDateTime' => now()->getTimestamp()])->assertNoContent();

    expect(Incident::query()->where('kind', 'downtime')->sole()->status)->toBe('resolved');
    Notification::assertSentOnDemand(IncidentMail::class, fn (IncidentMail $m): bool => $m->reason === 'recovered' && $m->downMinutes === 12 && count($m->during) === 1);
});

it('reports the scheduler stopping, and takes browser errors only while switched on', function (): void {
    $this->get(WT.'/up/scheduler')->assertStatus(503)->assertJson(['scheduler' => 'never ran']);
    Settings::db()->table('watchtower_heartbeats')->insert(['task' => 'watchtower:check', 'expression' => '* * * * *', 'last_started_at' => now()]);
    $this->get(WT.'/up/scheduler')->assertOk()->assertJson(['scheduler' => 'running']);

    $this->postJson(WT.'/watchtower/browser-error', ['message' => 'Cannot read name of undefined (sam@x.test)', 'page' => '/contacts/{id}',
        'stack' => 'at render (https://app.rightally.io/build/assets/app-3f9a1c2b.js:10:5)'])->assertNoContent();
    $i = Incident::query()->where('kind', 'browser')->sole();
    expect($i->title)->toContain('[email]')->and($i->file)->toBe('/build/assets/app.js:10');

    // A browser extension's own error (WT-TPWTMK, Dec 2026): not ours, not recorded.
    $this->postJson(WT.'/watchtower/browser-error', ['message' => 'Cannot read properties of undefined (reading \'?\')', 'page' => '/login', 'kind' => 'rejection',
        'stack' => "TypeError: Cannot read properties of undefined\n    at b (chrome-extension://abcdef/executors/200.js:1:761)"])->assertNoContent();
    expect(Incident::query()->where('kind', 'browser')->count())->toBe(1);

    Settings::save([...Settings::all(), 'browser_errors' => false], null);
    $this->postJson(WT.'/watchtower/browser-error', ['message' => 'Another crash'])->assertNoContent();
    expect(Incident::query()->where('kind', 'browser')->count())->toBe(1);
});

it('sends problems to Sentry only while HQ has it switched on, masked, as "test" in Test mode', function (): void {
    Http::fake(['o1.ingest.sentry.io/*' => Http::response('{}', 200)]);
    wtHigh('Off: nothing goes out');
    Http::assertNothingSent();

    $services = app(OutsideServices::class);
    $services->save(0, 'error_tracking', 'sentry', ['dsn' => 'https://abc123@o1.ingest.sentry.io/42'], [], null, $this->staff);
    $services->setMode(0, 'error_tracking', 'test', $this->staff);
    wtHigh();
    Http::assertSent(fn ($r): bool => $r->url() === 'https://o1.ingest.sentry.io/api/42/envelope/' && str_contains($r->body(), '"environment":"test"')
        && str_contains($r->body(), '[email]') && ! str_contains($r->body(), 'jane') && str_contains($r->header('X-Sentry-Auth')[0] ?? '', 'sentry_key=abc123'));
});

it('is HQ only, and shows the switches and the fix request', function (): void {
    $i = wtHigh();
    $this->actingAs($this->staff)->get(WT.'/hq/watchtower')->assertInertia(fn (Assert $p) => $p->component('hq/watchtower')
        ->where('settings.recipients', ['dev@rightally.test'])->where('summary.high', 1)->where('tracking', null)->has('rows.data', 1));
    $this->actingAs($this->staff)->get(WT.'/hq/watchtower/'.$i?->id)->assertInertia(fn (Assert $p) => $p->component('hq/watchtower-problem')
        ->where('fixRequest', fn (string $f): bool => str_contains($f, (string) $i?->reference())));

    $this->onTenantHost('acme');
    $this->actingAs(User::factory()->owner()->create())->get('/hq/watchtower')->assertNotFound();
});

it('resolves problems that have gone quiet for a week', function (): void {
    wtHigh();
    $this->travel(8)->days();
    $this->artisan('watchtower:sweep')->assertSuccessful();
    expect(Incident::query()->sole()->status)->toBe('resolved');
});

it('opens each number\'s problems, exports them, and marks several fixed at once (owner, Dec 2026)', function (): void {
    $a = wtHigh();
    $b = wtHigh('Mail bounced', 'POST mail/send');
    $this->actingAs($this->staff)->get(WT.'/hq/watchtower?view=all&since=today')->assertInertia(fn (Assert $p) => $p->where('filters.since', 'today')->has('rows.data', 2));
    $this->actingAs($this->staff)->get(WT.'/hq/watchtower?severity=critical')->assertInertia(fn (Assert $p) => $p->has('rows.data', 0));

    $csv = $this->actingAs($this->staff)->get(WT.'/hq/watchtower/export.csv?view=open')->assertOk()->streamedContent();
    expect($csv)->toContain('Reference,Severity,Status')->toContain((string) $a?->reference())->toContain('https://app.rightally.io/hq/watchtower/'.$a?->id);

    $this->actingAs($this->staff)->post(WT.'/hq/watchtower/bulk', ['action' => 'fixed', 'ids' => [$a?->id, $b?->id]])->assertRedirect();
    expect(Incident::query()->pluck('status')->unique()->all())->toBe(['fixed'])->and(Incident::query()->first()?->fixed_in)->toBe('v1.4.0');
});

it('marks problems fixed by a new release once it has run a day without them (owner, Dec 2026)', function (): void {
    $old = wtHigh();
    $this->artisan('watchtower:check')->assertSuccessful(); // notes v1.4.0
    $this->travel(2)->hours();
    config(['core.release' => 'v1.5.0']);
    $this->artisan('watchtower:check')->assertSuccessful(); // v1.5.0 starts
    $this->travel(1)->hours();
    $still = wtHigh('Still broken', 'GET still');
    $this->travel(24)->hours();
    $this->artisan('watchtower:check')->assertSuccessful();
    expect($old?->fresh()?->status)->toBe('fixed')->and($old?->fresh()?->fixed_in)->toBe('v1.5.0')
        ->and($still?->fresh()?->status)->toBe('new');
});

it('copies serious problems to GitHub issues with only what is safe in public, and closes or reopens them as Watchtower sees fit (owner, Dec 2026)', function (): void {
    $plain = app(Recorder::class)->record(Signal::fromThrowable(new RuntimeException('Deal 1001 not found for jane@acme.test at Acme Realty'), 'exception', 'GET contacts/{contact}', 'workspace'));
    $plain->forceFill(['severity' => 'high'])->save();
    $money = wtHigh();
    $money->forceFill(['severity' => 'critical'])->save();
    $quiet = app(Recorder::class)->record(Signal::fromThrowable(new LogicException('minor thing'), 'exception', 'GET deals', 'workspace')); // normal: no issue
    Http::fake(['api.github.com/repos/acme/app/issues' => Http::sequence()->push(['number' => 41], 201)->push(['number' => 42], 201),
        'api.github.com/*' => Http::response(['ok' => true], 200)]);

    // Off until a token is set.
    expect(app(GitHubIssues::class)->sync())->toBe(['opened' => 0, 'closed' => 0, 'reopened' => 0]);
    Http::assertNothingSent();

    config(['core.watchtower.github' => ['token' => 'test-token', 'repo' => 'acme/app']]);
    expect(app(GitHubIssues::class)->sync())->toBe(['opened' => 2, 'closed' => 0, 'reopened' => 0]);
    $sent = collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn ($r) => str_ends_with($r->url(), '/issues'))->values();
    expect($sent)->toHaveCount(2);
    // The money problem (critical) first: a bare issue for the owner.
    $owner = $sent[0]->data();
    expect($owner['title'])->toBe('[Watchtower] '.$money->reference().': Server error in a sensitive area')->and($owner['labels'])->toContain('needs-owner')
        ->and($owner['body'])->not->toContain('RuntimeException')->not->toContain('payouts')->not->toContain('jane')->toContain('The owner decides');
    $public = $sent[1]->data();
    expect($public['title'])->toContain($plain->reference())->toContain('RuntimeException in WatchtowerTest.php')
        ->and($public['labels'])->toBe(['watchtower', 'severity:high'])
        ->and($public['body'])->toContain('`RuntimeException`')->toContain('`GET contacts/{contact}`')->toContain('**In our code at:**')
        ->not->toContain('Deal')->not->toContain('jane')->not->toContain('Acme Realty')->not->toContain('[email]');
    expect($sent[1]->hasHeader('Authorization', 'Bearer test-token'))->toBeTrue();
    expect($plain->refresh()->github_issue)->toBe(42)->and($plain->github_open)->toBeTrue()->and($quiet->refresh()->github_issue)->toBeNull();

    // Fixed: a note and closed. Back again: reopened. Nothing twice.
    $plain->forceFill(['status' => 'fixed', 'fixed_in' => 'v1.5.0'])->save();
    expect(app(GitHubIssues::class)->sync())->toBe(['opened' => 0, 'closed' => 1, 'reopened' => 0])
        ->and($plain->refresh()->github_open)->toBeFalse();
    Http::assertSent(fn ($r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/issues/42') && $r['state'] === 'closed');
    $plain->forceFill(['status' => 'new', 'regressed_at' => now()])->save();
    expect(app(GitHubIssues::class)->sync())->toBe(['opened' => 0, 'closed' => 0, 'reopened' => 1]);
    expect(app(GitHubIssues::class)->sync())->toBe(['opened' => 0, 'closed' => 0, 'reopened' => 0]);

    $this->artisan('watchtower:github')->expectsOutputToContain('Opened 0')->assertSuccessful();
});

it('opens one issue for a failed scheduled task, named in full (Watchtower, Dec 2026)', function (): void {
    config(['core.watchtower.github' => ['token' => 'test-token', 'repo' => 'acme/app']]);
    Http::fake(['api.github.com/repos/acme/app/issues' => Http::response(['number' => 7], 201)]);
    $task = app(Recorder::class)->record(new Signal('scheduler', 'failed:ai:eval', 'Scheduled task "ai:eval" failed (exit code 1)', severity: 'high', location: 'command ai:eval', surface: 'console'));
    $echo = app(Recorder::class)->record(new Signal('exception', 'echo', 'Scheduled command failed', severity: 'high', exceptionClass: 'Exception',
        trace: "vendor/laravel/framework/src/Illuminate/Console/Scheduling/ScheduleRunCommand.php:209\n#0 vendor/x.php:1 a()", surface: 'console'));

    expect(app(GitHubIssues::class)->sync()['opened'])->toBe(1);
    Http::assertSentCount(1);
    Http::assertSent(fn ($r) => $r['title'] === '[Watchtower] '.$task->reference().': Scheduled task: Scheduled task "ai:eval" failed (exit code 1)'
        && str_contains($r['body'], 'Scheduled task "ai:eval" failed (exit code 1) (the details are in Watchtower)'));
    expect($echo->refresh()->github_issue)->toBe(0);
});

it('finds pages by menu name or everyday word, and the tabs and sections inside them, in the search box (owner, Dec 2026)', function (): void {
    $titles = fn (string $q): array => collect($this->actingAs($this->staff)->getJson(WT.'/search?q='.urlencode($q))->assertOk()->json('groups'))
        ->firstWhere('key', 'pages')['items'] ?? [];

    expect(collect($titles('watchtower'))->pluck('href')->all())->toContain('/hq/watchtower')
        ->and(collect($titles('system'))->pluck('href')->all())->toContain('/hq/watchtower')
        ->and(collect($titles('outside checks'))->firstWhere('href', '/hq/watchtower#outside-checks')['title'] ?? null)->toBe('System health › Outside checks')
        ->and(collect($titles('red team'))->pluck('href')->all())->toContain('/hq/ai?tab=security')
        ->and(collect($titles('claude'))->pluck('href')->all())->toContain('/hq/ai?tab=providers')
        ->and(collect($titles('chatgpt'))->pluck('href')->all())->toContain('/hq/connect#app-ai_chatgpt');

    // Only pages the person may open: an agent never finds HQ's.
    $tenant = $this->onTenantHost('acme');
    $agent = User::factory()->create();
    expect(collect($this->actingAs($agent)->getJson('http://acme.rightally.app/search?q=watchtower')->json('groups'))->firstWhere('key', 'pages'))->toBeNull();

    // QA 15 Dec (Lakshmi B007, Dinakar BUG-006): a broker finds the website assistant by "Ally" and the email signature.
    $owner = User::factory()->owner()->create();
    $broker = fn (string $q): array => collect(collect($this->actingAs($owner)->getJson('http://acme.rightally.app/search?q='.urlencode($q))->json('groups'))
        ->firstWhere('key', 'pages')['items'] ?? [])->pluck('href')->all();
    expect($broker('ally'))->toContain('/settings/ailly')
        ->and($broker('signature'))->toContain('/outreach/signature')
        ->and($broker('email signature'))->toContain('/outreach/signature');
});
