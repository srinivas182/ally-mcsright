<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Ads\Social\SocialPost;
use Modules\Ads\Social\SocialPosts;
use Modules\Ads\Studio\Render\FakeRenderer;
use Modules\Ads\Studio\Render\StudioRenderer;
use Modules\Connect\AppRegistry;
use Modules\Connect\Models\Connection;
use Modules\Core\Connect\AppCatalog;
use Modules\Core\Services\Catalog;
use Modules\Core\Services\ConnectionCheck;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Enums\TenantType;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use Modules\Marketing\Content\HqCover;
use Modules\Marketing\Content\Publisher;
use Modules\Sites\Content\StockPhotos;
use Modules\Sites\Models\SiteMedia;
use Modules\Sites\Models\SitePost;
use Modules\Sites\SiteSetup;

/*
| CT5: free stock photos for blog posts. Pexels (recommended), Pixabay or Openverse, set in HQ's Outside services. Only
| photos of homes, rooms and streets: anything whose words mention a person is skipped. The photo is saved in the
| website's own library with "Stock photo. Photo by … on Pexels" under it, and also fills the shared picture. In Test
| mode only RightAlly's own posts get photos; nothing found, or the service off, keeps the cover in the brand's colours.
*/

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-01 15:00', 'UTC'));
    config(['core.hq_host' => 'app.rightally.io', 'sites.media_cdn_url' => 'https://cdn.acme.test']);
    $this->artisan('tenants:bootstrap-hq');
    Notification::fake();
    Storage::fake('public');
    app()->instance(StudioRenderer::class, $this->renderer = new FakeRenderer);
    app()->instance('connect.dns', fn (string $host): array => ['93.184.216.34']);
    $img = imagecreatetruecolor(1600, 1000);
    imagefill($img, 0, 0, (int) imagecolorallocate($img, 120, 150, 180));
    ob_start();
    imagejpeg($img, null, 80);
    $jpeg = (string) ob_get_clean();
    Http::fake([
        'api.indexnow.org/*' => Http::response('', 200),
        'api.pexels.com/v1/search*' => Http::response(['photos' => [
            ['id' => 1, 'width' => 4000, 'url' => 'https://www.pexels.com/photo/1/', 'alt' => 'Woman cooking in a bright kitchen', 'photographer' => 'P One',
                'photographer_url' => 'https://www.pexels.com/@one', 'src' => ['original' => 'https://images.pexels.com/photos/1/one.jpeg']],
            ['id' => 2, 'width' => 4000, 'url' => 'https://www.pexels.com/photo/2/', 'alt' => 'Modern kitchen with white cabinets', 'photographer' => 'Ana Lima',
                'photographer_url' => 'https://www.pexels.com/@ana', 'src' => ['original' => 'https://images.pexels.com/photos/2/two.jpeg']],
        ]]),
        'images.pexels.com/*' => Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg']),
    ]);
});

function spService(string $mode): void
{
    DB::connection(Connections::control())->table('outside_services')->insert(['tenant_id' => 0, 'service' => 'stock_photos', 'provider' => 'pexels', 'mode' => $mode,
        'test_keys' => Crypt::encryptString('{"api_key":"pexels-test-key-123456"}'), 'live_keys' => Crypt::encryptString('{"api_key":"pexels-live-key-123456"}'),
        'test_contacts' => '', 'created_at' => now(), 'updated_at' => now()]);
}

/** A brokerage with a live website and a live writer, and one draft waiting. */
function spBrokerage(string $title): array
{
    $tenant = test()->onTenantHost('acme');
    $owner = User::factory()->owner()->create();
    $sites = app(SiteSetup::class);
    $site = $sites->create('modern', ['name' => 'Acme Realty', 'area' => 'Austin', 'city' => 'Austin', 'state' => 'TX'], $owner);
    SitePost::query()->where('site_id', $site->id)->delete();
    $sites->publish($site, true, $owner);
    $db = DB::connection(Connections::control());
    $desk = $db->table('content_desks')->insertGetId(['tenant_id' => $tenant->id, 'user_id' => null, 'state' => 'TX', 'mode' => 'live', 'level' => 1,
        'level_since' => now(), 'cities' => '["Austin"]', 'inputs' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $ulid = (string) Str::ulid();
    $db->table('content_drafts')->insert(['ulid' => $ulid, 'desk_id' => $desk, 'tenant_id' => $tenant->id, 'state' => 'TX', 'city' => 'Austin', 'kind' => 'post',
        'topic' => $title, 'title' => $title, 'slug' => Str::slug($title), 'description' => 'A plain guide for Austin.', 'body' => "Start here.\n\n## One\n\nWords about it.",
        'faq' => '[]', 'facts' => '[]', 'checks' => '[]', 'similarity' => 0.05, 'status' => 'review', 'created_at' => now(), 'updated_at' => now()]);

    return [$tenant, $owner, $ulid];
}

it('searches for places that suit the post, never people, and offers three providers with Pexels first', function (): void {
    expect(StockPhotos::query('Kitchen updates that pay off', '', 'Austin'))->toBe('modern kitchen interior')
        ->and(StockPhotos::query('Living in Round Rock: a neighborhood guide', '', 'Round Rock'))->toBe('Round Rock neighborhood street')
        ->and(StockPhotos::query('A note', '', ''))->toBe('house exterior')
        ->and(StockPhotos::query('Recruiting agents to your brokerage', '', 'Austin', true))->toBe('modern office interior')
        ->and(StockPhotos::showsPeople('Woman cooking in a bright kitchen'))->toBeTrue()
        ->and(StockPhotos::showsPeople('family, house, porch'))->toBeTrue()
        ->and(StockPhotos::showsPeople('Modern kitchen with white cabinets'))->toBeFalse();
    expect(array_keys(Catalog::get('stock_photos')['providers']))->toBe(['pexels', 'pixabay', 'openverse'])
        ->and(Catalog::recommended('stock_photos'))->toBe('pexels')->and(Catalog::category('stock_photos'))->toBe('Website and marketing');
});

it('gives a brokerage post a stock photo without people, saved with its credit, and names the photographer under it', function (): void {
    spService('live');
    [$tenant, $owner, $ulid] = spBrokerage('Kitchen updates that pay off in Austin');
    $url = app(Publisher::class)->approveForTenant($tenant->id, $ulid, $owner);

    $post = SitePost::query()->sole();
    $media = SiteMedia::query()->where('ulid', $post->cover_media)->sole();
    expect($media->credit)->toMatchArray(['id' => 'pexels:2', 'by' => 'Ana Lima', 'source' => 'Pexels'])->and($media->alt)->toBe('Modern kitchen with white cabinets')
        ->and($this->renderer->pages)->toBe([]); // no drawn cover needed
    Http::assertSent(fn (HttpRequest $r): bool => str_starts_with($r->url(), 'https://api.pexels.com/v1/search') && $r->header('Authorization')[0] === 'pexels-live-key-123456'
        && $r['query'] === 'modern kitchen interior');
    Http::assertNotSent(fn (HttpRequest $r): bool => str_contains($r->url(), 'photos/1/'));

    $html = $this->get('http://'.parse_url($url, PHP_URL_HOST).'/blog/'.$post->slug)->assertOk()->getContent();
    expect($html)->toContain('alt="Modern kitchen with white cabinets"')->toContain('Stock photo.')
        ->toContain('<a href="https://www.pexels.com/@ana" rel="nofollow noopener" target="_blank">Ana Lima</a>')
        ->toContain('<a href="https://www.pexels.com/photo/2/" rel="nofollow noopener" target="_blank">Pexels</a>');

    // The next post on the same website gets a different photo, or the drawn cover when none is left.
    $db = DB::connection(Connections::control());
    $ulid2 = (string) Str::ulid();
    $db->table('content_drafts')->insert(['ulid' => $ulid2, 'desk_id' => $db->table('content_desks')->value('id'), 'tenant_id' => $tenant->id, 'state' => 'TX', 'city' => 'Austin',
        'kind' => 'post', 'topic' => 'k', 'title' => 'More kitchen ideas', 'slug' => 'more-kitchen', 'description' => 'More.', 'body' => "Start.\n\n## One\n\nWords.",
        'faq' => '[]', 'facts' => '[]', 'checks' => '[]', 'similarity' => 0.05, 'status' => 'review', 'created_at' => now(), 'updated_at' => now()]);
    app(Publisher::class)->approveForTenant($tenant->id, $ulid2, $owner);
    $second = SitePost::query()->where('slug', 'more-kitchen-ideas')->sole();
    expect(SiteMedia::query()->where('ulid', $second->cover_media)->sole()->credit)->toBeNull()->and($this->renderer->pages)->toHaveCount(1);
});

it('keeps brokerages on drawn covers in Test mode, and when the service is off', function (): void {
    spService('test');
    [$tenant, $owner, $ulid] = spBrokerage('Kitchen updates that pay off in Austin');
    app(Publisher::class)->approveForTenant($tenant->id, $ulid, $owner);

    $post = SitePost::query()->sole();
    expect(SiteMedia::query()->where('ulid', $post->cover_media)->sole()->credit)->toBeNull()->and($this->renderer->pages)->toHaveCount(1);
    Http::assertNotSent(fn (HttpRequest $r): bool => str_contains($r->url(), 'pexels.com'));
});

it('gives RightAlly\'s own post a photo in Test mode, with og:image and the credit, and puts it in the shared picture', function (): void {
    spService('test');
    $hq = Tenant::query()->where('type', TenantType::Hq)->sole();
    app(TenantContext::class)->set($hq);
    $staff = User::factory()->owner()->create();
    $boss = User::factory()->make(['id' => 999999]);
    app(AppRegistry::class)->save(app(AppCatalog::class)->find('facebook_leads'), true, ['client_id' => '123', 'client_secret' => 's', 'verify_token' => 'v'], null, $boss);
    app(AppRegistry::class)->save(app(AppCatalog::class)->find('facebook_pages'), true, [], null, $boss);
    Connection::query()->create(['app_key' => 'facebook_pages', 'owner_user_id' => null, 'label' => 'Facebook Pages', 'status' => 'connected',
        'credentials' => ['access_token' => 'u', 'long_lived' => '1', 'expires_at' => (string) (time() + 86400 * 50), 'pages' => (string) json_encode(['222' => 'page-222'])],
        'settings' => ['pages' => [['id' => '222', 'name' => 'RightAlly']], 'instagram' => []], 'connected_by' => $staff->id]);
    Http::fake(['graph.facebook.com/v21.0/222/feed' => Http::response(['id' => '222_1'])]);
    $places = collect(app(SocialPosts::class)->places($staff))->pluck('key')->all();
    expect($places)->toHaveCount(1);
    $db = DB::connection(Connections::control());
    $desk = $db->table('content_desks')->insertGetId(['tenant_id' => 0, 'user_id' => null, 'state' => 'TX', 'mode' => 'live', 'level' => 1, 'level_since' => now(),
        'cities' => '["Austin"]', 'inputs' => json_encode(['share' => $places]), 'created_at' => now(), 'updated_at' => now()]);
    $ulid = (string) Str::ulid();
    $answer = 'A Texas brokerage platform keeps leads, deals, TREC forms, e-sign and commissions in one system, with broker review on every file, so agents stop retyping the same client into separate tools every day.';
    $db->table('content_drafts')->insert(['ulid' => $ulid, 'desk_id' => $desk, 'tenant_id' => 0, 'state' => 'TX', 'city' => 'Austin', 'kind' => 'post', 'topic' => 'x',
        'title' => 'Kitchen design trends Texas buyers ask about', 'slug' => 'tx-kitchens', 'description' => 'What buyers ask about kitchens.',
        'body' => $answer."\n\n## One\n\nWords.", 'faq' => '[]', 'facts' => '[]', 'checks' => '[]', 'similarity' => 0.05, 'status' => 'review', 'created_at' => now(), 'updated_at' => now()]);

    $url = app(Publisher::class)->approve($ulid, $staff);

    $row = $db->table('marketing_posts')->where('slug', 'tx-kitchens')->sole();
    $cover = HqCover::for($row);
    expect($cover)->not->toBeNull()->and($cover['credit'])->toMatchArray(['id' => 'pexels:2', 'by' => 'Ana Lima'])
        ->and($cover['hero'])->toStartWith('https://cdn.acme.test/marketing/covers/')->toEndWith('-1600.webp');
    Storage::disk('public')->assertExists($cover['path'].'-1600.webp');
    Storage::disk('public')->assertExists($cover['path'].'-800.webp');

    $html = $this->get(str_replace('https://', 'http://', $url))->assertOk()->getContent();
    expect($html)->toContain('<meta property="og:image" content="'.$cover['hero'].'">')->toContain('summary_large_image')
        ->toContain('class="wrap post-photo"')->toContain('Ana Lima</a>')->toContain('"image":"'.$cover['hero'].'"');

    app(TenantContext::class)->set($hq); // the page request above changed it
    expect(SocialPost::query()->sole()->image_url)->toStartWith('https://cdn.acme.test/marketing/share/')
        ->and(collect($this->renderer->pages)->contains(fn (string $h): bool => str_contains($h, 'data:image/webp;base64,')))->toBeTrue();
});

it('checks the Pexels key with one search', function (): void {
    expect(app(ConnectionCheck::class)->run('pexels', 'test', ['api_key' => 'pexels-test-key-123456']))->toBe(['ok' => true, 'message' => 'Connected. The keys work.']);
    Http::assertSent(fn (HttpRequest $r): bool => str_starts_with($r->url(), 'https://api.pexels.com/v1/search') && $r->header('Authorization')[0] === 'pexels-test-key-123456');
});
