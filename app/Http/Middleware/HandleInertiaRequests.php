<?php

namespace App\Http\Middleware;

use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Laravel\Fortify\Features;
use Modules\Billing\Credits\CreditLedger;
use Modules\Billing\PartnerMilestones;
use Modules\Billing\PaymentSettings;
use Modules\Billing\Usage\UsageMeter;
use Modules\Core\Branding\OfficeBrandSource;
use Modules\Core\Branding\WebsiteAddress;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Impersonation;
use Modules\Core\Identity\Security\TwoFactorPolicy;
use Modules\Core\Navigation\NavigationRegistry;
use Modules\Core\Notices\Notices;
use Modules\Core\Push\PushAlerts;
use Modules\Core\Simple\EasierReading;
use Modules\Core\Simple\SimpleMode;
use Modules\Core\Tenancy\TenantContext;
use Modules\Roster\Brokerage\BrokerageLicences;
use Modules\Sites\Agents\MissedEnquiries;
use Modules\Sites\Models\Site;
use Modules\Sites\Support\Designs;
use Modules\Team\Profile\ProfileFinish;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    /**
     * @return array{name: string, isHq: bool, logo: string|null, photo: string|null, branded: bool, website: string|null}|null
     */
    private function tenant(): ?array
    {
        $context = app(TenantContext::class);
        if (! $context->check()) {
            return null;
        }
        $hq = $context->current()->isHq();
        // BR2: the brokerage's logo and sign-in photo (from its website settings), unless it chose RightAlly's look.
        $brand = $hq ? null : app(OfficeBrandSource::class)->forCurrentTenant();
        $on = $brand !== null && $brand->mode !== 'off';

        return ['name' => $context->current()->name, 'isHq' => $hq, 'logo' => $on ? $brand->logo : null, 'photo' => $on ? $brand->photo : null,
            'branded' => $on && $brand->primary !== null,
            // WS1: the live website's address, for "Visit website" in the top bar (none in HQ, or before it is live).
            'website' => $hq ? null : self::website(),
            // QA 21 Dec (Lakshmi B119): the brokerage's home state, for forms that ask for a state.
            'state' => $hq ? null : $context->current()->state_code];
    }

    private static function website(): ?string
    {
        $address = WebsiteAddress::current();

        return $address !== null && $address['live'] ? 'https://'.$address['host'] : null;
    }

    /**
     * @return array{secondFactorMissing: bool, secondFactorDaysLeft: int|null, passkeyPrompt: bool}|null
     */
    private function security(Request $request): ?array
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return null;
        }

        $policy = app(TwoFactorPolicy::class);
        $hasPasskey = $user->passkeys()->exists();
        $dismissed = $user->passkey_prompt_dismissed_at;

        return [
            'secondFactorMissing' => $policy->mustSetUpNow($user),
            'secondFactorDaysLeft' => $policy->daysLeft($user), // SX3: the reminder during the grace period
            'passkeyPrompt' => Features::canManagePasskeys() && ! $hasPasskey && ($dismissed === null || $dismissed->lt(now()->subDays(30))),
        ];
    }

    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
            ],
            // The brokerage (or HQ) this page belongs to, and the menu this user may see.
            'tenant' => fn (): ?array => $this->tenant(),
            // The RightAlly site itself ("Powered by RightAlly" links here).
            'platformUrl' => 'https://'.config('core.platform_domain'),
            'security' => fn (): ?array => $this->security($request),
            'paymentsTestMode' => fn (): bool => app(PaymentSettings::class)->summary()['mode'] === 'test'
                && app(PaymentSettings::class)->summary()['test_set'],
            'impersonation' => function () use ($request): ?array {
                $data = app(Impersonation::class)->current($request);

                return $data === null ? null : ['by' => $data['by_name'], 'target' => $data['target_name'], 'expires_at' => $data['expires_at']];
            },
            'notices' => fn (): ?array => $request->user() instanceof User
                ? ['unread' => app(Notices::class)->unread($request->user())] : null,
            'simple' => fn (): ?array => $request->user() instanceof User ? ['mode' => SimpleMode::mode($request->user()), 'locale' => SimpleMode::locale($request->user()),
                'words' => SimpleMode::words(SimpleMode::locale($request->user())), 'locales' => SimpleMode::LOCALES] : null,
            'reading' => fn (): array => EasierReading::for($request->user() instanceof User ? $request->user() : null), // AX1
            'navigation' => fn (): array => app(NavigationRegistry::class)->for($request->user() instanceof User ? $request->user() : null),
            // The credit meter at the foot of the menu (brokerage workspaces only).
            'credits' => function () use ($request): ?array {
                $user = $request->user();
                $context = app(TenantContext::class);
                if (! $user instanceof User || $user->kind === UserKind::HqStaff || ! $context->check() || $context->current()->isHq()) {
                    return null;
                }

                $meter = app(CreditLedger::class)->meter($user);

                // Owners and staff also see this month's included texts, call minutes and map views.
                return $meter['scope'] === 'brokerage'
                    ? $meter + ['usage' => app(UsageMeter::class)->summary(), 'maps_paused' => app(UsageMeter::class)->mapsPaused()]
                    : $meter;
            },
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            // Dec 2026: the owner's pop-up when the agents' share reaches half, all or twice the fee.
            // Dec 2026: how complete the owner's or agent's profile is, for the "Finish your profile" banner (null at 100%).
            'profileProgress' => function () use ($request): ?int {
                $user = $request->user();
                $context = app(TenantContext::class);
                if (! $user instanceof User || ! class_exists(ProfileFinish::class) || ! ProfileFinish::for($user) || ! $context->check() || $context->current()->isHq()) {
                    return null;
                }
                $p = rescue(fn (): int => app(ProfileFinish::class)->percent($user), 100, false);

                return $p >= 100 ? null : $p;
            },
            // Dec 2026: an agent without a plan sees how many enquiries from their page went to the broker.
            // Dec 2026: the key a device needs to switch on alerts (null until HQ sets push keys).
            'pushKey' => fn (): ?string => $request->user() !== null ? (PushAlerts::keys()['public'] ?? null) : null,
            'missedEnquiries' => function () use ($request): ?array {
                $user = $request->user();
                $context = app(TenantContext::class);
                if (! $user instanceof User || ! $context->check() || $context->current()->isHq() || ! class_exists(MissedEnquiries::class)) {
                    return null;
                }

                return rescue(fn (): ?array => app(MissedEnquiries::class)->for($user), null, false);
            },
            'milestone' => function () use ($request): ?array {
                $user = $request->user();
                $context = app(TenantContext::class);
                if (! $user instanceof User || $user->kind !== UserKind::Owner || ! $context->check() || $context->current()->isHq() || ! class_exists(PartnerMilestones::class)) {
                    return null;
                }
                $m = PartnerMilestones::pending((int) $context->id());

                return $m === null ? null : $m + ['headline' => PartnerMilestones::headline($m['milestone'], $m['share_cents'], $m['fee_cents'])];
            },
            // LV3: the brokerage owner is asked to renew a licence that is expired, inactive, suspended or not found.
            'licenceAlert' => function () use ($request): ?array {
                $user = $request->user();
                $context = app(TenantContext::class);
                if (! $user instanceof User || $user->kind !== UserKind::Owner || ! $context->check() || $context->current()->isHq()
                    || ! class_exists(BrokerageLicences::class) || $request->is('settings/licences*')) {
                    return null;
                }
                $licences = app(BrokerageLicences::class);
                $problems = $licences->problems();

                // LV3: whether the website already uses a landing page design (else the pop-up offers one).
                $site = class_exists(Site::class) ? Site::query()->where('kind', 'brokerage')->first() : null;

                return $problems === [] ? null : ['licences' => $problems, 'mode' => $licences->siteMode(),
                    'landing_design' => $site === null || Designs::isLanding($site->template)];
            },
        ];
    }
}
