<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Modules\Ads\Studio\BrandKits;
use Modules\Core\Support\Connections;
use Modules\Sites\Models\Site;
use Modules\Sites\SiteSetup;

/*
| UX1: one logo for the brokerage (Brand kit → website), a full contact page, photo tiles for the areas served
| (including every MLS board's state), "Agent login" with the footer resources, and "Powered by RightAlly" in the
| website assistant.
*/

beforeEach(function (): void {
    Notification::fake();
    Storage::fake('public');
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create();
    $this->site = app(SiteSetup::class)->create('modern', ['name' => 'Acme Realty', 'area' => 'Houston', 'state' => 'TX', 'phone' => '(713) 555-0100',
        'email' => 'hi@acme.test', 'street' => '1 Main St', 'city' => 'Houston', 'zip' => '77002'], $this->owner);
    $this->site->update(['status' => 'live']);
});

it('uses the logo uploaded in the brand kit on the website too, trimmed of empty margins', function (): void {
    $img = imagecreatetruecolor(900, 400);
    imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
    imagefilledrectangle($img, 150, 100, 749, 299, imagecolorallocate($img, 20, 60, 200));
    $path = tempnam(sys_get_temp_dir(), 'logo').'.png';
    imagepng($img, $path);

    $this->actingAs($this->owner)->post('/studio/brand', ['for' => 'brokerage', 'logo' => new UploadedFile($path, 'logo.png', 'image/png', null, true)])->assertRedirect();

    $logo = (string) $this->site->fresh()->brand['logo_url'];
    expect($logo)->toContain('/logo-');
    $stored = Storage::disk('public')->get((string) DB::connection(Connections::cell())->table('studio_brand_kits')->whereNull('user_id')->value('logo_path'));
    [$w, $h] = getimagesizefromstring((string) $stored) ?: [0, 0];
    expect([$w, $h])->toBe([600, 200]);
});

it('puts the main colour chosen in the brand kit on the website, and leaves the design\'s own colours otherwise (QA 15 Dec, Lakshmi B006)', function (): void {
    $designs = (array) $this->site->fresh()->brand;
    $this->actingAs($this->owner)->post('/studio/brand', ['for' => 'brokerage', 'details' => ['display_name' => 'Acme']])->assertRedirect();
    expect($this->site->fresh()->brand['primary'] ?? null)->toBe($designs['primary'] ?? null); // nothing chosen: unchanged

    $this->actingAs($this->owner)->post('/studio/brand', ['for' => 'brokerage', 'colors' => ['primary' => '#0F4C81', 'accent' => '#C9A227']])->assertRedirect();
    expect($this->site->fresh()->brand['primary'])->toBe('#0f4c81')
        ->and($this->site->fresh()->brand['accent'] ?? null)->toBe($designs['accent'] ?? null); // the accent is still the default: unchanged
    expect((string) $this->get('http://acme.rightally.site/')->getContent())->toContain('#0f4c81');
});

it('turns away a logo that is too small to stay sharp', function (): void {
    $this->actingAs($this->owner)->post('/studio/brand', ['for' => 'brokerage', 'logo' => UploadedFile::fake()->image('tiny.png', 120, 40)])
        ->assertSessionHasErrors('logo');
});

it('shows a full contact page: call, email, visit with directions, office hours and the form', function (): void {
    // QA 30 Dec (B254): no made-up opening hours; they show once the owner enters them.
    $html = (string) $this->get('http://acme.rightally.site/contact')->assertOk()->getContent();
    expect($html)->toContain('Call or text')->toContain('href="tel:7135550100"')->toContain('Visit the office')->toContain('Get directions')
        ->not->toContain('Office hours')->not->toContain('Monday to Friday, 9am to 6pm')->toContain('Send us a message');
    $site = Site::query()->where('kind', 'brokerage')->firstOrFail();
    $site->update(['info' => ['hours' => 'Monday to Friday, 9am to 5pm'] + (array) $site->info]);
    expect((string) $this->get('http://acme.rightally.site/contact')->getContent())->toContain('Office hours')->toContain('Monday to Friday, 9am to 5pm');
});

it('shows the areas served as photo tiles, adding the cities of every MLS board state', function (): void {
    $board = DB::connection(Connections::control())->table('idx_boards')->where('state', 'FL')->value('id');
    DB::connection(Connections::control())->table('idx_subscriptions')->insert(['ulid' => (string) Str::ulid(), 'tenant_id' => $this->tenant->id, 'board_id' => $board,
        'status' => 'demo', 'reminders' => 0, 'created_at' => now(), 'updated_at' => now()]);

    $html = (string) $this->get('http://acme.rightally.site/')->assertOk()->getContent();
    expect($html)->toContain('class="area-tiles"')->toContain('Houston, TX')->toContain('Miami, FL')->toContain('Areas we serve');
});

it('lists "Agent login" with the footer resources and credits RightAlly in the assistant', function (): void {
    $html = (string) $this->get('http://acme.rightally.site/')->assertOk()->getContent();
    expect($html)->toContain('<li><a href="/backoffice" rel="nofollow">Agent login</a></li>')
        ->toContain('class="ailly-foot"')->toContain('>RightAlly</a>');
});

it('keeps one set of brand colours for the website and the brand kit, one logo, and an office phone that is a real number (QA 16 Dec, Deeksha B021, B022, B024; Lakshmi B006)', function (): void {
    // Website builder → brand kit.
    $this->actingAs($this->owner)->patch('/settings/website', ['brand' => ['primary' => '#8B0000', 'accent' => '#00A86B']])->assertSessionHasNoErrors();
    expect(app(BrandKits::class)->forUser($this->owner)['colors'])->toMatchArray(['primary' => '#8B0000', 'accent' => '#00A86B']);
    // A colour chosen in the brand kit reaches the website on every save, even when it is the same as last time.
    $this->actingAs($this->owner)->post('/studio/brand', ['for' => 'brokerage', 'colors' => ['primary' => '#0F4C81', 'accent' => '#00A86B']])->assertRedirect();
    $this->actingAs($this->owner)->post('/studio/brand', ['for' => 'brokerage', 'colors' => ['primary' => '#0F4C81', 'accent' => '#00A86B']])->assertRedirect();
    expect($this->site->fresh()->brand)->toMatchArray(['primary' => '#0f4c81', 'accent' => '#00a86b']);
    $html = (string) $this->get('http://acme.rightally.site/')->getContent();
    expect($html)->toContain('--accent: #00a86b')->toContain('site.css?v=46');
    expect((string) file_get_contents(public_path('site-assets/site.css')))->toContain(".section-title::after {\n    content: '';\n    display: block;\n    width: 3rem;");

    $this->actingAs($this->owner)->patch('/settings/website', ['info' => ['phone' => '12345678901234']])->assertSessionHasErrors('info.phone');
});
