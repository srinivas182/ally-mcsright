<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Ads\Studio\Render\FakeRenderer;
use Modules\Ads\Studio\Render\StudioRenderer;
use Modules\Core\Support\Connections;
use Modules\Marketing\Content\Publisher;
use Modules\Marketing\Content\Schedule;
use Modules\Marketing\Content\Topics;
use Modules\Marketing\Jobs\Announce;
use Modules\Sites\Content\AreaPages;
use Modules\Sites\Models\SitePost;
use Modules\Sites\SiteSetup;

/*
| CT3: the owner (or HQ) chooses which topics the writer covers — none ticked means all, ticked ones take turns — what
| it writes (blog posts, community pages on the area pages, or both) and how often (as earned, every other day, weekly,
| twice a week or monthly, at a chosen time). The schedule can only slow the writer down, never past what it earned.
*/

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-01 15:00', 'UTC')); // a Tuesday, 10:00 in Austin
    config(['core.hq_host' => 'app.rightally.io']);
    $this->artisan('tenants:bootstrap-hq');
    Http::fake(['api.indexnow.org/*' => Http::response('', 200)]);
    Storage::fake('public');
    app()->instance(StudioRenderer::class, new FakeRenderer);
    $this->tenant = $this->onTenantHost('acme');
    $this->tenant->forceFill(['timezone' => 'America/Chicago'])->save();
    $this->owner = User::factory()->owner()->create();
    $this->agent = User::factory()->create();
    $sites = app(SiteSetup::class);
    $site = $sites->create('modern', ['name' => 'Acme Realty', 'area' => 'Austin', 'state' => 'TX'], $this->owner);
    SitePost::query()->where('site_id', $site->id)->delete();
    $sites->publish($site, true, $this->owner);
});

function wpDesk(): stdClass
{
    return DB::connection(Connections::control())->table('content_desks')->where('tenant_id', test()->tenant->id)->whereNull('user_id')->sole();
}

function wpDraft(stdClass $desk, string $kind = 'post', string $slug = 'x'): string
{
    $ulid = (string) Str::ulid();
    DB::connection(Connections::control())->table('content_drafts')->insert(['ulid' => $ulid, 'desk_id' => $desk->id, 'tenant_id' => $desk->tenant_id, 'state' => 'TX',
        'city' => 'Austin', 'kind' => $kind, 'topic' => 'x', 'title' => 'Living in Travis Heights: homes, getting around and what is nearby', 'slug' => $slug,
        'description' => 'Homes, streets and things to do.', 'body' => "Travis Heights has older bungalows on tree-lined streets.\n\n## Getting around\n\nIt is a short ride downtown.",
        'faq' => '[]', 'facts' => '[]', 'checks' => '[]', 'similarity' => 0.05, 'status' => 'review', 'created_at' => now(), 'updated_at' => now()]);

    return $ulid;
}

it('lists every topic in a group, and none that rank places by who lives there', function (): void {
    expect(array_keys(Topics::TENANT_GROUPS))->toEqualCanonicalizing(array_keys(Topics::TENANT))
        ->and(array_keys(Topics::HQ_GROUPS))->toEqualCanonicalizing(array_keys(Topics::HQ));
    $words = mb_strtolower(json_encode([Topics::TENANT, Topics::TENANT_GROUPS]));
    foreach (['safest', 'safe neighbo', 'best schools', 'family-friendly', 'crime'] as $steering) {
        expect($words)->not->toContain($steering);
    }
});

it('saves the broker\'s topics, page types and schedule; the chosen topics take turns, longest-unused first', function (): void {
    $this->actingAs($this->owner)->post('/settings/blog-writer', ['mode' => 'live', 'state' => 'TX', 'cities' => 'Austin', 'words' => 'Our words.',
        'topics' => ['pricing', 'staging', 'not-a-topic'], 'kinds' => 'both', 'schedule' => ['every' => 'weekly', 'days' => ['tue'], 'time' => '08:00']])->assertSessionHasNoErrors();
    $desk = wpDesk();
    $inputs = json_decode((string) $desk->inputs, true);
    expect($inputs['topics'])->toBe(['pricing', 'staging'])->and($inputs['kinds'])->toBe('both')
        ->and($inputs['schedule'])->toEqual(['every' => 'weekly', 'days' => ['tue'], 'date' => '1', 'time' => '08:00']); // MySQL keeps JSON keys in its own order

    expect(array_keys(Topics::chosen($desk, Topics::TENANT)))->toBe(['pricing', 'staging']);
    $first = Topics::next($desk, Topics::chosen($desk, Topics::TENANT));
    expect($first['topic'])->toBe('pricing');
    expect(array_keys(Topics::chosen($desk, Topics::TENANT)))->toBe(['staging', 'pricing']); // pricing was just used: staging's turn

    // Nothing ticked: every topic.
    $this->actingAs($this->owner)->post('/settings/blog-writer', ['mode' => 'live', 'state' => 'TX', 'cities' => 'Austin', 'words' => 'Our words.', 'topics' => []]);
    expect(Topics::chosen(wpDesk(), Topics::TENANT))->toHaveCount(count(Topics::TENANT));
});

it('writes only the evening before a publishing day, and publishes at the chosen time', function (): void {
    $this->actingAs($this->owner)->post('/settings/blog-writer', ['mode' => 'live', 'state' => 'TX', 'cities' => 'Austin', 'words' => 'Our words.',
        'schedule' => ['every' => 'weekly', 'days' => ['thu'], 'time' => '08:00']])->assertSessionHasNoErrors();
    $desk = wpDesk();

    // Tuesday night in Austin: tomorrow is Wednesday, not a publishing day. Wednesday night: yes.
    expect(Schedule::writeTonight($desk, CarbonImmutable::parse('2026-09-02 03:45', 'UTC')))->toBeFalse()
        ->and(Schedule::writeTonight($desk, CarbonImmutable::parse('2026-09-03 03:45', 'UTC')))->toBeTrue();

    // Approved on Wednesday evening: it goes live Thursday at 8:00 in Austin, and search engines are told then.
    $this->travelTo(CarbonImmutable::parse('2026-09-03 01:00', 'UTC'));
    Queue::fake();
    app(Publisher::class)->approveForTenant($this->tenant->id, wpDraft($desk), $this->owner);
    $post = SitePost::query()->sole();
    expect($post->status)->toBe('published')->and($post->published_at->toIso8601String())->toBe('2026-09-03T13:00:00+00:00')->and($post->isLive())->toBeFalse();
    Queue::assertPushed(Announce::class, fn (Announce $j): bool => $j->delay instanceof DateTimeInterface && CarbonImmutable::instance($j->delay)->eq($post->published_at));

    // Monthly on the last day, and the default with no time: as soon as approved.
    expect(Schedule::clean(['every' => 'monthly', 'date' => 'last'])['date'])->toBe('last')
        ->and(Schedule::clean(['every' => 'monthly', 'date' => '31'])['date'])->toBe('1')
        ->and(Schedule::clean([])['time'])->toBe('');
});

it('lets only the broker change what, when and which topics; an agent keeps their ideas', function (): void {
    $this->actingAs($this->owner)->post('/settings/blog-writer', ['mode' => 'live', 'state' => 'TX', 'cities' => 'Austin', 'words' => 'Our words.', 'agent' => $this->agent->id,
        'topics' => ['pricing'], 'schedule' => ['every' => 'twice', 'days' => ['tue', 'fri'], 'time' => '09:00']])->assertSessionHasNoErrors();
    $this->actingAs($this->agent)->post('/settings/blog-writer', ['ideas' => 'Why our street floods less', 'topics' => [], 'schedule' => ['every' => 'default']])->assertSessionHasNoErrors();

    $inputs = json_decode((string) DB::connection(Connections::control())->table('content_desks')->where('user_id', $this->agent->id)->value('inputs'), true);
    expect($inputs['topics'])->toBe(['pricing'])->and($inputs['schedule']['every'])->toBe('twice')->and($inputs['ideas'])->toBe(['Why our street floods less']);
});

it('puts an approved community page on its area page, in the brokerage\'s own words', function (): void {
    $this->actingAs($this->owner)->post('/settings/blog-writer', ['mode' => 'live', 'state' => 'TX', 'cities' => 'Austin', 'words' => 'Our words.', 'kinds' => 'community']);
    $url = app(Publisher::class)->approveForTenant($this->tenant->id, wpDraft(wpDesk(), 'community', 'travis-heights-austin-tx'), $this->owner);

    expect($url)->toEndWith('/market/travis-heights-austin-tx')
        ->and(app(AreaPages::class)->intro('travis-heights-austin-tx'))->toBe("Travis Heights has older bungalows on tree-lined streets.\n\nIt is a short ride downtown.")
        ->and(SitePost::query()->count())->toBe(0);
});
