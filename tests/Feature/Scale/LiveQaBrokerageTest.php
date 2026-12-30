<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Modules\Core\Tenancy\Actions\ProvisionTenant;
use Modules\Core\Tenancy\Data\ProvisionTenantData;
use Modules\Core\Tenancy\Enums\TenantType;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use Modules\Sites\Models\Site;

/* Live checks (30 Dec 2026): QA Realty opens with the run's own password and two-step key, and locks after the run. */

afterEach(function (): void {
    putenv('QA_PASSWORD');
    putenv('QA_TOTP_SECRET');
});

function openQaRealty(string $password = 'a-random-run-password-0123456789', string $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXQ'): void
{
    putenv("QA_PASSWORD={$password}");
    putenv("QA_TOTP_SECRET={$secret}");
}

it('opens QA Realty in production with the run password, two-step owner, agents and a live website; safe to run again', function (): void {
    config(['core.hq_host' => 'app.rightally.io']);
    $this->artisan('tenants:bootstrap-hq');
    app()->detectEnvironment(fn (): string => 'production');
    openQaRealty();
    $this->artisan('qa:live-brokerage')->assertSuccessful();
    $this->artisan('qa:live-brokerage')->assertSuccessful();

    $tenant = Tenant::query()->where('slug', 'qa-realty')->sole();
    expect((bool) $tenant->billing_exception)->toBeTrue();
    app(TenantContext::class)->runAs($tenant, function (): void {
        $owner = User::query()->where('email', 'qa-owner@example.test')->sole();
        expect(Hash::check('a-random-run-password-0123456789', $owner->password))->toBeTrue()
            ->and($owner->two_factor_confirmed_at)->not->toBeNull()
            ->and(decrypt($owner->two_factor_secret))->toBe('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXQ')
            ->and(User::query()->whereIn('email', ['qa-agent@example.test', 'qa-agent2@example.test'])->count())->toBe(2)
            ->and(Site::query()->where('kind', 'brokerage')->sole()->status)->toBe('live');
    });
});

it('locks every QA Realty sign-in: the run password stops working and the two-step key is gone', function (): void {
    config(['core.hq_host' => 'app.rightally.io']);
    $this->artisan('tenants:bootstrap-hq');
    openQaRealty();
    $this->artisan('qa:live-brokerage')->assertSuccessful();
    $this->artisan('qa:live-brokerage', ['--lock' => true])->assertSuccessful();

    app(TenantContext::class)->runAs(Tenant::query()->where('slug', 'qa-realty')->sole(), function (): void {
        User::query()->whereIn('email', ['qa-owner@example.test', 'qa-agent@example.test', 'qa-agent2@example.test'])->get()
            ->each(fn (User $u) => expect(Hash::check('a-random-run-password-0123456789', $u->password))->toBeFalse()
                ->and($u->two_factor_secret)->toBeNull());
    });
});

it('refuses a short password or a bad two-step key, and never takes over another brokerage at that address', function (): void {
    config(['core.hq_host' => 'app.rightally.io']);
    $this->artisan('tenants:bootstrap-hq');
    openQaRealty('short', 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXQ');
    $this->artisan('qa:live-brokerage')->assertFailed();
    openQaRealty('a-random-run-password-0123456789', 'not-base32');
    $this->artisan('qa:live-brokerage')->assertFailed();
    expect(Tenant::query()->where('slug', 'qa-realty')->exists())->toBeFalse();

    Tenant::query()->where('slug', 'qa-realty')->delete();
    $real = app(ProvisionTenant::class)->handle(new ProvisionTenantData(
        TenantType::Brokerage, 'Real Brokerage', 'qa-realty', 'owner@real.test', 'Real Owner', 'signup-123', 'TX'));
    openQaRealty();
    $this->artisan('qa:live-brokerage')->assertFailed();
    $this->artisan('qa:live-brokerage', ['--lock' => true])->assertFailed();
    expect(Tenant::query()->where('slug', 'qa-realty')->sole()->is($real))->toBeTrue();
});
