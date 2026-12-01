<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Modules\Ads\Studio\Render\FakeRenderer;
use Modules\Ads\Studio\Render\StudioRenderer;
use Modules\Sites\Content\ShareCard;
use Modules\Sites\SiteSetup;

/*
| OG1: every page shared from a brokerage's website, an agent's pages or RightAlly's website shows a picture: its own
| (a listing photo, a post's cover) or its title on a card in the website's colours, 1200 × 630. Titles are in Title
| Case. Only titles our pages asked for can be drawn.
*/

beforeEach(function (): void {
    Notification::fake();
    Storage::fake('public');
    app()->instance(StudioRenderer::class, $this->renderer = new FakeRenderer);
});

it('gives brokerage pages a Title Case title and a share card with the page title, drawn once', function (): void {
    $tenant = $this->onTenantHost('acme');
    $owner = User::factory()->owner()->create();
    $sites = app(SiteSetup::class);
    $site = $sites->create('modern', ['name' => 'Acme Realty', 'area' => 'Austin', 'state' => 'TX'], $owner);
    $sites->publish($site, true, $owner);
    $host = 'http://'.$sites->liveHost();

    $html = (string) $this->get($host.'/privacy')->assertOk()->getContent();
    expect($html)->toContain('<title>Privacy Policy')->toContain('<meta name="twitter:card" content="summary_large_image">');
    preg_match('#<meta property="og:image" content="([^"]+)"#', $html, $m);
    $card = html_entity_decode($m[1] ?? '');
    expect($card)->toContain('/og.jpg?t=Privacy+policy&s=');

    $this->get(str_replace('https://', 'http://', $card))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    $this->get(str_replace('https://', 'http://', $card))->assertOk();
    expect($this->renderer->pages)->toHaveCount(1) // drawn once, then kept
        ->and($this->renderer->pages[0])->toContain('Privacy Policy')->toContain('Acme Realty')->toContain('width:1200px;height:630px');
    // Other words cannot be drawn under the brokerage's address.
    $this->get($host.'/og.jpg?t=Something+else&s=0000')->assertNotFound();
    expect(ShareCard::valid((int) $tenant->id, 'Privacy policy', 'nope'))->toBeFalse();
});

it('gives RightAlly\'s own pages a Title Case title and a share card', function (): void {
    config(['core.hq_host' => 'app.rightally.io']);
    $this->artisan('tenants:bootstrap-hq');
    $html = (string) $this->get('http://rightally.io/blog')->assertOk()->getContent();
    preg_match('#<title>([^<]+)</title>#', $html, $t);
    preg_match('#<meta property="og:image" content="([^"]+)"#', $html, $m);
    expect($t[1] ?? '')->not->toBe('')->and($m[1] ?? '')->toContain('/og.jpg?t=');
    $url = parse_url(html_entity_decode($m[1]));
    $this->get('http://rightally.io/og.jpg?'.$url['query'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    expect($this->renderer->pages[0])->toContain('RightAlly')->toContain('For brokerages and agents');
});

it('still shows a picture when the server cannot draw one (QA1: no Chrome on the server)', function (): void {
    app()->instance(StudioRenderer::class, new class implements StudioRenderer
    {
        public function render(string $html, int $width, int $height): string
        {
            throw new RuntimeException('Chrome is not installed');
        }
    });
    config(['core.hq_host' => 'app.rightally.io']);
    $this->artisan('tenants:bootstrap-hq');
    $html = (string) $this->get('http://rightally.io/blog')->assertOk()->getContent();
    preg_match('#<meta property="og:image" content="([^"]+)"#', $html, $m);
    $url = parse_url(html_entity_decode($m[1] ?? ''));
    $response = $this->get('http://rightally.io/og.jpg?'.($url['query'] ?? ''))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    expect($response->getContent())->toBe(file_get_contents(public_path('og/rightally.jpg')));
});
