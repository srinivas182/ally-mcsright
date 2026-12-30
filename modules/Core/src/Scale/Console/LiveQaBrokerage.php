<?php

declare(strict_types=1);

namespace Modules\Core\Scale\Console;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Core\Tenancy\Actions\ProvisionTenant;
use Modules\Core\Tenancy\Data\ProvisionTenantData;
use Modules\Core\Tenancy\Enums\TenantType;
use Modules\Core\Tenancy\Host;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use Modules\Sites\Models\Site;
use Modules\Sites\SiteSetup;

/**
 * Live checks on rightally.app (30 Dec 2026, owner's request): the test brokerage "QA Realty" that the browser tests
 * sign in to after each deploy. It belongs to no one, pays for nothing, and its people use example.test addresses
 * (which cannot receive mail).
 *
 * There is no fixed password. Each test run makes a new random password and two-step key and hands them to the
 * server (scripts/ops/deploy-from-github.sh "qa-open"), which runs this command with them in QA_PASSWORD and
 * QA_TOTP_SECRET (environment, never the command line). When the run ends, --lock gives every QA Realty person a new
 * random password nobody knows and removes the two-step key, so between runs no one can sign in.
 *
 * It only ever touches the brokerage it made itself (provisioning key "live-qa") and never deletes anything.
 */
final class LiveQaBrokerage extends Command
{
    public const SLUG = 'qa-realty';

    private const KEY = 'live-qa';

    /** Email => [kind, first name, last name]. */
    private const PEOPLE = [
        'qa-owner@example.test' => [UserKind::Owner, 'Quinn', 'Owner'],
        'qa-agent@example.test' => [UserKind::Agent, 'Avery', 'Agent'],
        'qa-agent2@example.test' => [UserKind::Agent, 'Blake', 'Agent'],
    ];

    protected $signature = 'qa:live-brokerage {--lock : lock the QA Realty sign-ins with a random password nobody knows}';

    protected $description = 'Open (or lock) the QA Realty test brokerage for the live checks on rightally.app';

    public function handle(ProvisionTenant $provision, TenantContext $tenants): int
    {
        $taken = Tenant::query()->where('slug', self::SLUG)->where('provisioning_key', '!=', self::KEY)->exists();
        if ($taken) {
            $this->error('A brokerage that is not QA Realty already uses the address '.self::SLUG.'. Nothing changed.');

            return self::FAILURE;
        }

        if ($this->option('lock')) {
            $tenant = Tenant::query()->where('provisioning_key', self::KEY)->first();
            if ($tenant !== null) {
                $tenants->runAs($tenant, function (): void {
                    User::query()->whereIn('email', array_keys(self::PEOPLE))->get()->each(fn (User $u) => $u->forceFill([
                        'password' => Hash::make(Str::random(64)), 'two_factor_secret' => null, 'two_factor_recovery_codes' => null,
                        'two_factor_confirmed_at' => null, 'remember_token' => null,
                    ])->save());
                });
            }
            $this->info('QA Realty is locked.');

            return self::SUCCESS;
        }

        $password = (string) getenv('QA_PASSWORD');
        $secret = (string) getenv('QA_TOTP_SECRET');
        if (strlen($password) < 24 || preg_match('/^[A-Z2-7]{32}$/', $secret) !== 1) {
            $this->error('QA_PASSWORD (24+ characters) and QA_TOTP_SECRET (32 base32 letters) must be set for this run.');

            return self::FAILURE;
        }

        $tenant = $provision->handle(new ProvisionTenantData(TenantType::Brokerage, 'QA Realty', self::SLUG, 'qa-owner@example.test', 'Quinn Owner', self::KEY, 'TX'));
        // The brokerage pays for every plan, so the checks can open every page; no card, no charges.
        $tenant->forceFill(['billing_exception' => true])->save();

        $tenants->runAs($tenant, function () use ($password, $secret): void {
            $hash = Hash::make($password);
            $owner = null;
            foreach (self::PEOPLE as $email => [$kind, $first, $last]) {
                $user = User::query()->updateOrCreate(['email' => $email], ['kind' => $kind, 'status' => UserStatus::Active, 'first_name' => $first,
                    'last_name' => $last, 'password' => $hash]);
                $user->forceFill(['email_verified_at' => $user->email_verified_at ?? now()])->save();
                if ($kind === UserKind::Owner) {
                    // Owners always use two-step sign-in; the run's own key, gone again when it locks.
                    $user->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_recovery_codes' => encrypt((string) json_encode([Str::random(20)])),
                        'two_factor_confirmed_at' => now()])->save();
                    $owner = $user;
                }
            }
            if ($owner !== null && ! Site::query()->where('kind', 'brokerage')->exists()) {
                $sites = app(SiteSetup::class);
                $sites->publish($sites->create('modern', ['name' => 'QA Realty'], $owner), true, $owner);
            }
        });
        $this->info('QA Realty is open for this run.');
        // The addresses the browser tests use (no secrets here).
        $this->line('Back office: https://'.Host::platformHostFor(self::SLUG));
        $this->line('Website: https://'.self::SLUG.'.'.(string) config('sites.platform_domain'));

        return self::SUCCESS;
    }
}
