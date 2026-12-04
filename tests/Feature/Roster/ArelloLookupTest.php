<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Billing\Signup\LicenceCheck;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use Modules\Roster\Brokerage\BrokerageLicences;
use Modules\Roster\Verification\ArelloLookup;
use Modules\Roster\Verification\ServiceVerifier;

/*
| B5 (broker feedback, Dec 2026): a sign-up's license is checked against the state's own list first; for a state
| without one, with ARELLO when HQ turned it on in Outside services; failing that, HQ confirms it by hand. HQ gets a
| heads-up when it opens a state whose licenses can't be checked automatically.
*/

beforeEach(function (): void {
    config(['core.hq_host' => 'app.rightally.io']);
    $this->artisan('tenants:bootstrap-hq');
    $this->staff = app(TenantContext::class)->runAs(Tenant::query()->where('type', 'hq')->sole(), fn () => User::factory()->hqStaff()->create());
});

function arelloOn(string $mode = 'test'): void
{
    $keys = Crypt::encryptString((string) json_encode(['api_key' => 'arello-test-token']));
    DB::connection(Connections::control())->table('outside_services')->insert(['tenant_id' => 0, 'service' => 'licence_lookup', 'provider' => 'arello', 'mode' => $mode,
        'test_keys' => $keys, 'live_keys' => $keys, 'test_contacts' => '', 'created_at' => now(), 'updated_at' => now()]);
}

function arelloAnswers(array $body, int $status = 200): void
{
    Http::fake([ArelloLookup::URL => Http::response($body, $status)]);
}

it('leaves a state without a license list to HQ when ARELLO is off', function (): void {
    Http::fake();
    expect(app(ServiceVerifier::class)->lookup('AL', '000012345', 'Doe')['status'])->toBe('unknown')
        ->and(ServiceVerifier::coverage('AL'))->toBe('hq')
        ->and(BrokerageLicences::assess('AL', 'Alabama', '000012345', 'John Doe')['status'])->toBe('unchecked');
    Http::assertNothingSent();
});

it('checks a state without a license list with ARELLO, sending only the state, number and last name', function (): void {
    arelloOn();
    arelloAnswers(['results' => [['licenseNumber' => '000012345', 'licenseStatus' => 'Active', 'licenseExpirationDate' => '01/31/2030', 'lastName' => 'DOE', 'licenseType' => 'Broker']]]);

    $found = app(ServiceVerifier::class)->lookup('AL', '000012345', 'Doe');
    expect($found)->toBe(['status' => 'active', 'expires_on' => '2030-01-31', 'last_name' => 'DOE'])
        ->and(ServiceVerifier::coverage('AL'))->toBe('arello');
    Http::assertSent(fn (Request $r): bool => $r->url() === ArelloLookup::URL && $r->hasHeader('Authorization', 'Bearer arello-test-token')
        && $r->data() === ['jurisdiction' => 'AL', 'licenseNumber' => '000012345', 'lastName' => 'Doe', 'searchMode' => 'test']);

    // The same search again (a person retrying the form) isn't paid for twice.
    app(ServiceVerifier::class)->lookup('AL', '12345', 'Doe');
    Http::assertSentCount(1);

    // Sign-up records that ARELLO made the check.
    $check = app(LicenceCheck::class)->check('AL', 'Alabama', '000012345', 'John Doe');
    expect($check['status'])->toBe('active')->and($check['method'])->toBe('arello')->and($check['error'])->toBeNull();
});

it('searches live records only in Live mode', function (): void {
    arelloOn('live');
    arelloAnswers([['LicenseNumber' => 'BRK.0099', 'LicenseStatus' => 'Expired', 'LicenseExpirationDate' => '2024-05-01']]);
    expect(app(ServiceVerifier::class)->lookup('GA', 'BRK-0099', 'Smith')['status'])->toBe('expired');
    Http::assertSent(fn (Request $r): bool => $r['searchMode'] === 'live' && $r['jurisdiction'] === 'GA');
});

it('stops a sign-up whose license ARELLO doesn\'t find, or shows as not active', function (): void {
    arelloOn();
    arelloAnswers(['results' => []]);
    $check = app(LicenceCheck::class)->check('AL', 'Alabama', '999', 'Jo Nobody');
    expect($check['status'])->toBe('not_found')->and($check['error'])->toContain('An active real estate license is required to sign up');

    expect(ArelloLookup::read([['licenseNumber' => '999', 'licenseStatus' => 'Revoked']], '999')['status'])->toBe('suspended')
        ->and(ArelloLookup::read([['licenseNumber' => '999', 'licenseStatus' => 'Inactive']], '999')['status'])->toBe('inactive')
        ->and(ArelloLookup::read([['licenseNumber' => '999', 'licenseStatus' => 'Active', 'licenseExpirationDate' => '2020-01-01']], '999')['status'])->toBe('expired')
        ->and(ArelloLookup::read([['licenseNumber' => '111', 'licenseStatus' => 'Active']], '999')['status'])->toBe('not_found');
});

it('falls back to HQ checking by hand when ARELLO can\'t be reached', function (): void {
    arelloOn();
    arelloAnswers(['error' => 'unauthorized'], 401);
    expect(BrokerageLicences::assess('AL', 'Alabama', '000012345', 'John Doe')['status'])->toBe('unchecked');
});

it('uses the state\'s own list first, without asking ARELLO', function (): void {
    arelloOn();
    Http::fake();
    ServiceVerifier::load('TX', "License Number,License Status,Full Name\n0654321,Active,\"DOE, JANE\"\n");
    expect(app(ServiceVerifier::class)->lookup('TX', '654321', 'Doe')['status'])->toBe('active')
        ->and(ServiceVerifier::coverage('TX'))->toBe('state_data');
    Http::assertNothingSent();
});

it('gives HQ a heads-up when it opens a state whose licenses can\'t be checked automatically', function (): void {
    $url = 'http://app.rightally.io/hq/idx/states/';
    $this->actingAs($this->staff)->put($url.'GA', ['enabled' => true])->assertRedirect()
        ->assertSessionHas('inertia.flash_data.toast', fn (array $t): bool => $t['type'] === 'warning' && str_contains($t['message'], 'HQ must confirm each sign-up\'s license by hand'));
    $this->actingAs($this->staff)->get('http://app.rightally.io/hq/idx')->assertInertia(fn (Assert $p) => $p
        ->where('states', fn ($states) => collect($states)->firstWhere('code', 'GA')['licences'] === 'hq'));
    $this->actingAs($this->staff)->get('http://app.rightally.io/hq/licence-data')->assertInertia(fn (Assert $p) => $p->where('arello', false));

    arelloOn();
    $this->actingAs($this->staff)->put($url.'GA', ['enabled' => true])
        ->assertSessionHas('inertia.flash_data.toast', fn (array $t): bool => $t['type'] === 'success' && str_contains($t['message'], 'checked with ARELLO'));
    $this->actingAs($this->staff)->get('http://app.rightally.io/hq/licence-data')->assertInertia(fn (Assert $p) => $p->where('arello', true));
});
