<?php

declare(strict_types=1);

use App\Models\User;
use Modules\Roster\Brokerage\BrokerageLicences;
use Modules\Sites\Models\Site;
use Modules\Sites\SiteSetup;

/*
| QA (Lakshmi B033): a website created at sign-up and kept back until the brokerage has a good license goes live by
| itself, in the design chosen, as soon as a license is good. A draft the owner is working on is left alone.
*/

beforeEach(function (): void {
    $this->tenant = $this->onTenantHost('acme');
    $this->owner = User::factory()->owner()->create();
    $this->web = 'http://acme.rightally.site';
});

it('puts a sign-up website kept back for its license live once a license is good', function (): void {
    app(BrokerageLicences::class)->save('TX', '0999999', 'Acme Realty', 'not_found', null);
    $site = app(SiteSetup::class)->launch('aurum', ['name' => 'Acme Realty'], 'draft');
    expect($site->status)->toBe('draft');
    $this->get($this->web.'/')->assertSee('Our new website is coming soon.');

    app(BrokerageLicences::class)->save('TX', '0999999', 'Acme Realty', 'active', '2028-01-31');
    $this->get($this->web.'/')->assertOk()->assertDontSee('Our new website is coming soon.');
    expect($site->fresh()->status)->toBe('live')->and(((array) $site->fresh()->seo)['held_for_licence'] ?? null)->toBeNull();
});

it('leaves a draft the owner is still working on alone', function (): void {
    $site = app(SiteSetup::class)->create('aurum', ['name' => 'Acme Realty'], $this->owner);
    expect(Site::query()->whereKey($site->id)->value('status'))->toBe('draft');
    $this->get($this->web.'/')->assertSee('Our new website is coming soon.');
});
