<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Ads\Studio\Render\FakeRenderer;
use Modules\Ads\Studio\Render\StudioRenderer;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Enums\TenantType;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use Modules\Marketing\Content\AutoPublish;
use Modules\Marketing\Content\Publisher;
use Modules\Marketing\Content\TenantDesk;
use Modules\Marketing\Notifications\AutoPublished;
use Modules\Sites\Models\SitePost;
use Modules\Sites\SiteSetup;

/*
| CT2: a writer that publishes on its own — off by default, switched on only by the brokerage owner (or HQ for its
| own desks) after confirming their password and accepting that they supervise what goes out, only once the writer is
| trusted, and on hold by itself whenever it is not. Every day something goes live, that person gets the links.
*/

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-01 09:00', 'UTC'));
    config(['core.hq_host' => 'app.rightally.io']);
    $this->artisan('tenants:bootstrap-hq');
    Http::fake(['api.indexnow.org/*' => Http::response('', 200)]);
    Storage::fake('public');
    app()->instance(StudioRenderer::class, new FakeRenderer);
    Notification::fake();
});

function apDesk(int $tenantId, int $level): stdClass
{
    $db = DB::connection(Connections::control());
    $id = $db->table('content_desks')->insertGetId(['tenant_id' => $tenantId, 'user_id' => null, 'state' => 'TX', 'mode' => 'live', 'level' => $level,
        'level_since' => now(), 'cities' => '["Austin"]', 'inputs' => '{}', 'created_at' => now(), 'updated_at' => now()]);

    return $db->table('content_desks')->where('id', $id)->first();
}

function apDraft(stdClass $desk, string $title, string $kind = 'post'): string
{
    $ulid = (string) Str::ulid();
    $answer = 'A Texas brokerage platform keeps leads, deals, TREC forms, e-sign and commissions in one system, with broker review on every file, so agents stop retyping the same client into separate tools every day.';
    DB::connection(Connections::control())->table('content_drafts')->insert(['ulid' => $ulid, 'desk_id' => $desk->id, 'tenant_id' => $desk->tenant_id, 'state' => 'TX',
        'city' => 'Austin', 'kind' => $kind, 'topic' => $title, 'title' => $title, 'slug' => 'tx-'.Str::slug($title),
        'description' => 'Leads, deals, forms and commissions in one system for Texas brokerages and their agents.', 'body' => $answer."\n\n## More\n\nMore words here.",
        'faq' => '[]', 'facts' => '[]', 'checks' => '[]', 'similarity' => 0.05, 'status' => 'review', 'created_at' => now(), 'updated_at' => now()]);

    return $ulid;
}

/** A brokerage with a live website; returns [tenant, owner, staff]. */
function apBrokerage(): array
{
    $tenant = test()->onTenantHost('acme');
    $owner = User::factory()->owner()->create();
    $staff = User::factory()->staff()->create();
    $sites = app(SiteSetup::class);
    $site = $sites->create('modern', ['name' => 'Acme Realty', 'area' => 'Austin', 'state' => 'TX'], $owner);
    SitePost::query()->where('site_id', $site->id)->delete();
    $sites->publish($site, true, $owner);

    return [$tenant, $owner, $staff];
}

it('is off by default and only the owner can switch it on, after a password check, accepting the terms, once the writer is trusted', function (): void {
    [$tenant, $owner, $staff] = apBrokerage();
    $starting = apDesk($tenant->id, 1);
    $trusted = apDesk($tenant->id, 2);
    expect(AutoPublish::on($trusted))->toBeFalse();

    // No fresh password: the change is not made.
    $this->actingAs($owner)->post('/settings/blog-writer/desks/'.$trusted->id.'/auto', ['on' => true, 'accept' => true]);
    expect(AutoPublish::on(DB::connection(Connections::control())->table('content_desks')->find($trusted->id)))->toBeFalse();

    $confirmed = fn (User $u) => $this->actingAs($u)->withSession(['auth.password_confirmed_at' => time()]);
    $confirmed($staff)->post('/settings/blog-writer/desks/'.$trusted->id.'/auto', ['on' => true, 'accept' => true])->assertSessionHasErrors('auto');
    $confirmed($owner)->post('/settings/blog-writer/desks/'.$starting->id.'/auto', ['on' => true, 'accept' => true])->assertSessionHasErrors('auto');
    $confirmed($owner)->post('/settings/blog-writer/desks/'.$trusted->id.'/auto', ['on' => true])->assertSessionHasErrors('accept');
    $confirmed($owner)->post('/settings/blog-writer/desks/'.$trusted->id.'/auto', ['on' => true, 'accept' => true])->assertSessionHasNoErrors();

    $desk = DB::connection(Connections::control())->table('content_desks')->find($trusted->id);
    expect(AutoPublish::on($desk))->toBeTrue()->and((int) $desk->auto_by)->toBe($owner->id)->and($desk->auto_terms)->toBe(AutoPublish::TERMS);

    // Another brokerage's desk is never reachable from here.
    $other = apDesk(Tenant::factory()->create()->id, 2);
    $confirmed($owner)->post('/settings/blog-writer/desks/'.$other->id.'/auto', ['on' => true, 'accept' => true])->assertNotFound();

    $confirmed($owner)->post('/settings/blog-writer/desks/'.$trusted->id.'/auto', ['on' => false])->assertSessionHasNoErrors();
    expect(AutoPublish::on(DB::connection(Connections::control())->table('content_desks')->find($trusted->id)))->toBeFalse();
});

it('publishes the day\'s checked draft overnight and emails the owner, and holds off by itself when the writer drops a level', function (): void {
    [$tenant, $owner] = apBrokerage();
    $desk = apDesk($tenant->id, 2);
    app(AutoPublish::class)->set($desk, true, $owner, true);
    apDraft($desk, 'Selling your Austin home this spring');

    $this->artisan('content:tenant-desks')->assertSuccessful(); // today's draft already exists, so nothing new is written

    app(TenantContext::class)->set($tenant);
    $post = SitePost::query()->sole();
    expect($post->status)->toBe('published')->and($post->title)->toBe('Selling your Austin home this spring');
    Notification::assertSentTo($owner, AutoPublished::class, fn (AutoPublished $n): bool => count($n->posts) === 1 && str_contains($n->posts[0]['url'], '/blog/'));

    // Indexing fell: the desk is back at level 1, so tomorrow's draft waits for a person.
    DB::connection(Connections::control())->table('content_desks')->where('id', $desk->id)->update(['level' => 1]);
    $this->travel(1)->days();
    $next = apDraft($desk, 'Moving to Austin: a practical guide');
    $this->artisan('content:tenant-desks')->assertSuccessful();
    expect(DB::connection(Connections::control())->table('content_drafts')->where('ulid', $next)->value('status'))->toBe('review');
    expect(AutoPublish::blocked(DB::connection(Connections::control())->table('content_desks')->find($desk->id)))->toContain('Trusted');
});

it('stops publishing on its own when the owner who switched it on is no longer the owner', function (): void {
    [$tenant, $owner] = apBrokerage();
    $desk = apDesk($tenant->id, 2);
    app(AutoPublish::class)->set($desk, true, $owner, true);
    $draft = apDraft($desk, 'Selling your Austin home this spring');
    $owner->forceFill(['kind' => 'staff'])->save();

    expect(app(AutoPublish::class)->run($desk, app(Publisher::class)))->toBe([]);
    expect(DB::connection(Connections::control())->table('content_drafts')->where('ulid', $draft)->value('status'))->toBe('review');
});

it('lets HQ publish its own trusted state pages on their own', function (): void {
    $hq = Tenant::query()->where('type', TenantType::Hq)->sole();
    $by = app(TenantContext::class)->runAs($hq, fn () => User::factory()->owner()->create());
    $desk = apDesk(0, 2);
    app(AutoPublish::class)->set($desk, true, $by, true);
    expect(DB::connection(Connections::control())->table('content_desks')->find($desk->id)->auto_terms)->toBe(AutoPublish::TERMS_HQ);
    apDraft($desk, 'Brokerage software for Texas', 'landing');

    $done = app(TenantContext::class)->runAs($hq, fn (): array => app(AutoPublish::class)->run($desk, app(Publisher::class)));
    expect($done)->toHaveCount(1)->and($done[0]['url'])->toContain('/tx/');
    Notification::assertSentTo($by, AutoPublished::class, fn (AutoPublished $n): bool => $n->hq);
    expect(TenantDesk::FEATURE)->toBe('content.blog');
});
