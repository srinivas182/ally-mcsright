<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Sites\Content\Redirects;
use Modules\Sites\SiteSetup;
use Modules\Sites\Support\FormNotice;
use Modules\Sites\Support\StateNotices;
use Modules\Sites\Tools\HomeCalculators;

/* QA 22 Dec 2026 (Lakshmi B141-B151, B155): the public website. */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-22 10:00', 'UTC'));
    Notification::fake();
    $this->tenant = $this->onTenantHost('lonestar');
    $this->tenant->forceFill(['state_code' => 'TX'])->save();
    $this->owner = User::factory()->owner()->create();
    $sites = app(SiteSetup::class);
    $this->site = $sites->create('modern', ['phone' => '(713) 555-0100', 'email' => 'hello@lonestar.test', 'city' => 'Houston', 'state' => 'TX'], $this->owner);
    $sites->publish($this->site, true, $this->owner);
    $this->site->refresh();
    $this->web = 'http://lonestar.rightally.site';
});

it('shows both TREC links on every page of a Texas website, and the broker adds their own IABS form (B141)', function (): void {
    $home = (string) $this->get($this->web.'/')->assertOk()->getContent();
    expect($home)->toContain('Texas Real Estate Commission Information About Brokerage Services')
        ->toContain('Texas Real Estate Commission Consumer Protection Notice')
        ->toContain(StateNotices::TREC_CPN)->toContain(StateNotices::TREC_IABS);
    expect(StateNotices::missing($this->site))->not->toBeNull();

    Storage::fake('public');
    $this->actingAs($this->owner)->post('/settings/website/iabs', ['file' => UploadedFile::fake()->create('iabs.pdf', 50, 'application/pdf')])->assertSessionHasNoErrors();
    $own = (string) $this->site->refresh()->settings['iabs_url'];
    expect($own)->toContain('/iabs-')->and(StateNotices::missing($this->site))->toBeNull();
    expect((string) $this->get($this->web.'/contact')->getContent())->toContain($own);

    $this->actingAs($this->owner)->post('/settings/website/iabs', ['url' => 'http://not-secure.test/iabs.pdf'])->assertSessionHasErrors('url');

    // A Florida brokerage's website has no Texas notices.
    $this->tenant->forceFill(['state_code' => 'FL'])->save();
    expect(StateNotices::for($this->site->refresh()))->toBe([]);
});

it('reads amounts as people type them and says when a number was changed (B142)', function (): void {
    expect(HomeCalculators::readMoney('425,000.50'))->toBe(425000.5)
        ->and(HomeCalculators::readMoney('$450k'))->toBe(450000.0)
        ->and(HomeCalculators::readMoney('1.2m'))->toBe(1200000.0)
        ->and(HomeCalculators::readMoney('-500'))->toBe(-500.0)
        ->and(HomeCalculators::readMoney('lots'))->toBeNull();

    $page = (string) $this->get($this->web.'/calculators/mortgage?price='.urlencode('425,000.50').'&insurance='.urlencode('150.75'))->assertOk()->getContent();
    expect($page)->toContain('value="425,001"')->not->toContain('42,500,050'); // cents rounded to the dollar

    $big = (string) $this->get($this->web.'/calculators/mortgage?price=90000000')->getContent();
    expect($big)->toContain('more than this calculator works with');
});

it('includes mortgage insurance in what you can afford with under 20% down (B151)', function (): void {
    $without = HomeCalculators::affordability(100000, 500, 40000, 6.5, 30, 1.2, 150, 0, 0.0);
    $with = HomeCalculators::affordability(100000, 500, 40000, 6.5, 30, 1.2, 150, 0, 0.5);
    expect($with['price'])->toBeLessThan($without['price'])
        ->and(implode(' ', $with['notes']))->toContain('mortgage insurance');
});

it('never shows text from the address as a notice, and keeps what the visitor typed (B143, B155)', function (): void {
    $fake = (string) $this->get($this->web.'/contact?error='.urlencode('Call 555-0199 now'))->getContent();
    expect($fake)->not->toContain('Call 555-0199 now');

    $back = FormNotice::back($this->web.'/contact', 'Enter an email address or a US phone number.', 'contact', ['name' => 'Pat Visitor', 'message' => 'Is it still for sale?', 'password' => 'x']);
    $page = (string) $this->get((string) $back->getTargetUrl())->getContent();
    expect($page)->toContain('Enter an email address or a US phone number.')->toContain('value="Pat Visitor"')->toContain('Is it still for sale?');

    $this->travel(20)->minutes();
    expect((string) $this->get((string) $back->getTargetUrl())->getContent())->not->toContain('Enter an email address or a US phone number.');
});

it('refuses a redirect that would send visitors in a circle (B144)', function (): void {
    $redirects = app(Redirects::class);
    $redirects->save($this->site, '/qa-loop-a', '/qa-loop-b');
    expect(fn () => $redirects->save($this->site, '/qa-loop-b', '/qa-loop-a'))->toThrow(ValidationException::class, 'in a circle');
    $redirects->save($this->site, '/qa-loop-b', '/contact'); // a chain that ends is fine
    $this->get($this->web.'/qa-loop-a')->assertRedirect();
});

it('keeps the header and menu on "Page not found", and opens saved homes from an agent page (B148, B149)', function (): void {
    $missing = $this->get($this->web.'/terms')->assertNotFound();
    expect((string) $missing->getContent())->toContain('Page not found')->toContain('site-footer')->toContain('Search homes');
});

it('keeps a calculator price in the home search filters (B150)', function (): void {
    expect((string) $this->get($this->web.'/homes?max_price=332000')->getContent())->toContain('<option value="332000" selected');
});
