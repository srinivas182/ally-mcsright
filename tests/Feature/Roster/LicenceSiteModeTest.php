<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Tenancy\TenantContext;
use Modules\Roster\Brokerage\BrokerageLicences;
use Modules\Sites\SiteSetup;

/*
| LV3 (owner's decision, November 2026): what a brokerage's public website shows by its licences. An active licence:
| the whole website. None active but one being checked: a landing page about the brokerage, without listings, in the
| landing design nearest its own. Every licence expired, inactive, suspended or not found: "coming soon" everywhere,
| and the owner is asked to renew it in a pop-up.
*/

beforeEach(function (): void {
    Notification::fake();
    Storage::fake('public');
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create(['first_name' => 'Dana', 'last_name' => 'Brooks']);
    $sites = app(SiteSetup::class);
    $this->site = $sites->create('modern', ['name' => 'Acme Realty', 'area' => 'Austin', 'state' => 'TX'], $this->owner);
    $sites->publish($this->site, true, $this->owner); // no licences kept yet: the whole website
    $this->host = 'http://'.$sites->liveHost();
});

it('shows the whole website, a landing page while a license is checked, or "coming soon"', function (): void {
    $licences = app(BrokerageLicences::class);
    expect($licences->siteMode())->toBe('full');
    expect($this->get($this->host.'/')->assertOk()->getContent())->toContain('Acme Realty');

    $licences->save('TX', '0123999', 'Dana Brooks', 'new', null);
    expect($licences->siteMode())->toBe('landing')->and($licences->mayPublish())->toBeTrue();
    $home = (string) $this->get($this->host.'/')->assertOk()->getContent();
    expect($home)->toContain('How we can help')->toContain('href="/about"')->toContain('href="/contact"')->not->toContain('href="/homes"');
    $this->get($this->host.'/homes')->assertRedirect('/');
    $this->get($this->host.'/about')->assertOk();

    $licences->save('TX', '0123999', 'Dana Brooks', 'expired', '2025-01-31');
    expect($licences->siteMode())->toBe('closed')->and($licences->mayPublish())->toBeFalse();
    foreach (['/', '/about', '/blog', '/homes'] as $path) {
        $this->get($this->host.$path)->assertOk()->assertSee('Coming soon')->assertHeader('X-Robots-Tag', 'noindex');
    }

    $licences->save('TX', '0654321', 'Dana Brooks', 'active', null);
    expect($licences->siteMode())->toBe('full');
    expect((string) $this->get($this->host.'/')->getContent())->not->toContain('Coming soon');
});

it('asks the owner, and only the owner, to renew a license that is not active', function (): void {
    app(BrokerageLicences::class)->save('TX', '0777777', 'Dana Brooks', 'expired', '2025-01-31');

    $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('licenceAlert.mode', 'closed')
        ->where('licenceAlert.licences.0', ['state' => 'TX', 'number' => '0777777', 'status' => 'expired']));
    $this->actingAs($this->owner)->get('/settings/website')->assertInertia(fn (Assert $p) => $p->where('licence_landing', false));
    $agent = User::factory()->create(['kind' => UserKind::Agent]);
    $this->actingAs($agent)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('licenceAlert', null));

    app(TenantContext::class)->set($this->tenant);
    app(BrokerageLicences::class)->save('TX', '0654321', 'Dana Brooks', 'new', null);
    $this->actingAs($this->owner)->get('/settings/website')->assertInertia(fn (Assert $p) => $p->where('licence_landing', true));
});

it('lets the broker switch to a landing page design without a license, and back to a listing design once it is active', function (): void {
    $licences = app(BrokerageLicences::class);
    $licences->save('TX', '0123999', 'Dana Brooks', 'expired', '2025-01-31');
    $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('licenceAlert.landing_design', false));
    $this->actingAs($this->owner)->get('/settings/website')->assertInertia(fn (Assert $p) => $p->where('listing_designs', false));
    // Listing designs wait for a licence; landing page designs are allowed.
    $this->actingAs($this->owner)->patch('/settings/website', ['template' => 'aurum'])->assertSessionHasErrors('template');
    $this->actingAs($this->owner)->patch('/settings/website', ['template' => 'legacy'])->assertSessionHasNoErrors();
    expect($this->site->fresh()->template)->toBe('legacy');
    $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('licenceAlert.landing_design', true));

    // Being checked: the chosen landing design shows, with its own pages (the website's own home page has home search).
    app(TenantContext::class)->set($this->tenant);
    $licences->save('TX', '0123999', 'Dana Brooks', 'new', null);
    $home = (string) $this->get($this->host.'/')->assertOk()->getContent();
    expect($home)->toContain('How we can help')->toContain('theme-legacy')->not->toContain('href="/homes"');

    // Licence active: a listing design again, and the website's own pages come back.
    app(TenantContext::class)->set($this->tenant);
    $licences->save('TX', '0654321', 'Dana Brooks', 'active', null);
    $this->actingAs($this->owner)->patch('/settings/website', ['template' => 'modern'])->assertSessionHasNoErrors();
    expect((string) $this->get($this->host.'/')->getContent())->not->toContain('How we can help');
});
