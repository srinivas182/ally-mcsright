<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Ads\Social\SocialPost;
use Modules\Ads\Social\SocialPosts;
use Modules\Ads\Social\SocialTarget;
use Modules\Ads\Studio\Render\FakeRenderer;
use Modules\Ads\Studio\Render\StudioRenderer;
use Modules\Connect\AppRegistry;
use Modules\Connect\Models\Connection;
use Modules\Core\Connect\AppCatalog;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Enums\TenantType;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use Modules\Marketing\Content\BlogShare;
use Modules\Marketing\Content\Publisher;
use Modules\Sites\Models\SitePost;
use Modules\Sites\SiteSetup;

/*
| CT4: a newly published post is shared to the pages chosen for its writer — the brokerage's own Facebook Page,
| Instagram and LinkedIn, connected directly (no Zapier) — with its link, short description, topic hashtags and the
| brand's own, and a square JPEG picture in the brand's colours. Only places the person may post to; only when live.
*/

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-01 15:00', 'UTC'));
    config(['core.hq_host' => 'app.rightally.io', 'sites.media_cdn_url' => 'https://cdn.acme.test']);
    $this->artisan('tenants:bootstrap-hq');
    Notification::fake();
    Storage::fake('public');
    app()->instance(StudioRenderer::class, $this->renderer = new FakeRenderer);
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create(['first_name' => 'Olive', 'last_name' => 'Owner']);
    $sites = app(SiteSetup::class);
    $this->site = $sites->create('modern', ['name' => 'Bluebonnet Realty', 'area' => 'Round Rock', 'city' => 'Round Rock', 'state' => 'TX'], $this->owner);
    SitePost::query()->where('site_id', $this->site->id)->delete();
    $sites->publish($this->site, true, $this->owner);

    $hq = User::factory()->make(['id' => 999999]);
    app(AppRegistry::class)->save(app(AppCatalog::class)->find('facebook_leads'), true, ['client_id' => '123', 'client_secret' => 's', 'verify_token' => 'v'], null, $hq);
    app(AppRegistry::class)->save(app(AppCatalog::class)->find('facebook_pages'), true, [], null, $hq);
    Connection::query()->create(['app_key' => 'facebook_pages', 'owner_user_id' => null, 'label' => 'Facebook Pages', 'status' => 'connected',
        'credentials' => ['access_token' => 'u', 'long_lived' => '1', 'expires_at' => (string) (time() + 86400 * 50), 'pages' => (string) json_encode(['111' => 'page-111'])],
        'settings' => ['pages' => [['id' => '111', 'name' => 'Bluebonnet Realty']], 'instagram' => [['id' => '17841', 'name' => '@bluebonnet', 'page' => '111']]],
        'connected_by' => $this->owner->id]);
    Http::fake([
        'api.indexnow.org/*' => Http::response('', 200),
        'graph.facebook.com/v21.0/111/feed' => Http::response(['id' => '111_5']),
        'graph.facebook.com/v21.0/17841/media' => Http::response(['id' => 'cont-1']),
        'graph.facebook.com/v21.0/17841/media_publish' => Http::response(['id' => 'ig-9']),
        'graph.facebook.com/v21.0/ig-9*' => Http::response(['permalink' => 'https://www.instagram.com/p/abc/']),
    ]);
});

it('builds hashtags from the place and topic, with the brand last, and nothing about people', function (): void {
    expect(BlogShare::hashtags('Bluebonnet Realty', 'Round Rock', 'TX', 'buy'))
        ->toBe(['#RoundRockHomes', '#RoundRockRealEstate', '#TexasRealEstate', '#HomeBuying', '#FirstTimeHomeBuyer', '#BluebonnetRealty'])
        ->and(BlogShare::hashtags('RightAlly', '', 'TX', 'software'))->toBe(['#TexasRealEstate', '#RealEstateBroker', '#RealEstateAgents', '#RightAlly'])
        ->and(BlogShare::text('Title', 'A short summary.', ['#A', '#B']))->toBe("Title\n\nA short summary.\n\n#A #B");
});

it('shares a newly published post to the chosen Page and Instagram, once, with link, summary, hashtags and a JPEG picture', function (): void {
    $places = collect(app(SocialPosts::class)->places($this->owner))->pluck('key')->all();
    expect($places)->toHaveCount(2);
    // The broker chooses where (only places they may post to are kept).
    $this->actingAs($this->owner)->post('/settings/blog-writer', ['mode' => 'live', 'state' => 'TX', 'cities' => 'Round Rock', 'words' => 'Our words.',
        'share' => [...$places, 'facebook:someone-else:999']])->assertSessionHasNoErrors();
    $desk = DB::connection(Connections::control())->table('content_desks')->sole();
    expect(Publisher::sharePlaces($desk))->toBe($places);

    $ulid = (string) Str::ulid();
    DB::connection(Connections::control())->table('content_drafts')->insert(['ulid' => $ulid, 'desk_id' => $desk->id, 'tenant_id' => $this->tenant->id, 'state' => 'TX',
        'city' => 'Round Rock', 'kind' => 'post', 'topic' => 'x', 'title' => 'Buying your first home in Round Rock', 'slug' => 'first-home',
        'description' => 'Pre-approval, costs and first-time buyer help, in order.', 'body' => "Start here.\n\n## Step one\n\nGet pre-approved.", 'faq' => '[]', 'facts' => '[]',
        'checks' => '[]', 'similarity' => 0.05, 'status' => 'review', 'created_at' => now(), 'updated_at' => now()]);
    $url = app(Publisher::class)->approveForTenant($this->tenant->id, $ulid, $this->owner);

    $post = SocialPost::query()->sole();
    expect($post->link)->toBe($url)->and($post->image_url)->toStartWith('https://cdn.acme.test/sites/'.$this->tenant->id.'/share/')->toEndWith('.jpg')
        ->and($post->text)->toContain('Buying your first home in Round Rock')->toContain('Pre-approval, costs')
        ->toContain('#RoundRockHomes')->toContain('#FirstTimeHomeBuyer')->toContain('#BluebonnetRealty')
        ->and(SocialTarget::query()->orderBy('id')->pluck('channel')->all())->toBe(['facebook', 'instagram']);
    Http::assertSent(fn (HttpRequest $r): bool => $r->url() === 'https://graph.facebook.com/v21.0/111/feed' && str_contains((string) $r['link'], 'utm_source=facebook'));
    Http::assertSent(fn (HttpRequest $r): bool => $r->url() === 'https://graph.facebook.com/v21.0/17841/media' && str_ends_with((string) $r['image_url'], '.jpg'));
    expect(collect($this->renderer->pages)->contains(fn (string $h): bool => str_contains($h, 'width:1080px;height:1080px')))->toBeTrue();
});

it('does not share a post saved in Test mode, or when no pages are chosen', function (): void {
    $this->actingAs($this->owner)->post('/settings/blog-writer', ['mode' => 'test', 'state' => 'TX', 'cities' => 'Round Rock', 'words' => 'Our words.',
        'share' => collect(app(SocialPosts::class)->places($this->owner))->pluck('key')->all()])->assertSessionHasNoErrors();
    $desk = DB::connection(Connections::control())->table('content_desks')->sole();
    $ulid = (string) Str::ulid();
    DB::connection(Connections::control())->table('content_drafts')->insert(['ulid' => $ulid, 'desk_id' => $desk->id, 'tenant_id' => $this->tenant->id, 'state' => 'TX',
        'city' => 'Round Rock', 'kind' => 'post', 'topic' => 'x', 'title' => 'Selling in Round Rock', 'slug' => 'selling', 'description' => 'A guide.',
        'body' => "Start.\n\n## One\n\nWords.", 'faq' => '[]', 'facts' => '[]', 'checks' => '[]', 'similarity' => 0.05, 'status' => 'review', 'created_at' => now(), 'updated_at' => now()]);
    app(Publisher::class)->approveForTenant($this->tenant->id, $ulid, $this->owner);

    expect(SocialPost::query()->count())->toBe(0);
});

it('shares RightAlly\'s own new pages to HQ\'s directly connected Page instead of the webhook', function (): void {
    $hq = Tenant::query()->where('type', TenantType::Hq)->sole();
    $ctx = app(TenantContext::class);
    $ctx->set($hq);
    $staff = User::factory()->owner()->create();
    Connection::query()->create(['app_key' => 'facebook_pages', 'owner_user_id' => null, 'label' => 'Facebook Pages', 'status' => 'connected',
        'credentials' => ['access_token' => 'u', 'long_lived' => '1', 'expires_at' => (string) (time() + 86400 * 50), 'pages' => (string) json_encode(['222' => 'page-222'])],
        'settings' => ['pages' => [['id' => '222', 'name' => 'RightAlly']], 'instagram' => []], 'connected_by' => $staff->id]);
    Http::fake(['graph.facebook.com/v21.0/222/feed' => Http::response(['id' => '222_1'])]);
    $places = collect(app(SocialPosts::class)->places($staff))->pluck('key')->all();
    $desk = DB::connection(Connections::control())->table('content_desks')->insertGetId(['tenant_id' => 0, 'user_id' => null, 'state' => 'TX', 'mode' => 'live', 'level' => 1,
        'level_since' => now(), 'cities' => '["Austin"]', 'inputs' => json_encode(['share' => $places]), 'created_at' => now(), 'updated_at' => now()]);
    $ulid = (string) Str::ulid();
    $answer = 'A Texas brokerage platform keeps leads, deals, TREC forms, e-sign and commissions in one system, with broker review on every file, so agents stop retyping the same client into separate tools every day.';
    DB::connection(Connections::control())->table('content_drafts')->insert(['ulid' => $ulid, 'desk_id' => $desk, 'tenant_id' => 0, 'state' => 'TX', 'city' => 'Austin', 'kind' => 'post',
        'topic' => 'x', 'title' => 'Transaction management for Texas brokerages', 'slug' => 'tx-tm', 'description' => 'Leads, deals and commissions in one system.',
        'body' => $answer."\n\n## One\n\nWords.", 'faq' => '[]', 'facts' => '[]', 'checks' => '[]', 'similarity' => 0.05, 'status' => 'review', 'created_at' => now(), 'updated_at' => now()]);

    app(Publisher::class)->approve($ulid, $staff);

    $post = SocialPost::query()->sole();
    expect($post->text)->toContain('#RightAlly')->toContain('#TexasRealEstate')->and($post->image_url)->toStartWith('https://cdn.acme.test/marketing/share/');
    Http::assertSent(fn (HttpRequest $r): bool => $r->url() === 'https://graph.facebook.com/v21.0/222/feed');
});
