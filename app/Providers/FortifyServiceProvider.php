<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Laravel\Fortify\Contracts\RedirectsIfTwoFactorAuthenticatable;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Modules\Core\Identity\Auth\LoginResponse;
use Modules\Core\Identity\Directory;
use Modules\Core\Identity\Security\SingleSignOn;
use Modules\Core\Identity\Security\SkipTwoFactorOnTrustedDevice;
use Modules\Core\Tenancy\Host;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LoginResponseContract::class, LoginResponse::class);
        $this->app->singleton(TwoFactorLoginResponse::class, LoginResponse::class);
        // Skip the 2FA prompt on devices the user chose to trust for 30 days.
        $this->app->scoped(RedirectsIfTwoFactorAuthenticatable::class, fn ($app) => $app->make(SkipTwoFactorOnTrustedDevice::class));
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        // Only active users of this tenant (the user provider is tenant-scoped). Failures are
        // neutral: the response never reveals whether the email exists or why it failed.
        Fortify::authenticateUsing(function (Request $request): ?User {
            $user = User::query()->where('email', Str::lower(trim((string) $request->input(Fortify::username()))))->first();

            if ($user === null || ! $user->isActive() || $user->password === null
                || ! Hash::check((string) $request->input('password'), $user->password)) {
                return null;
            }

            return $user;
        });
    }

    /**
     * LOGIN1: on HQ's address, someone from a brokerage who tried to sign in is shown where their email signs in.
     *
     * @return array{finder: string, brokerages: list<array{name: string, url: string}>}|null
     */
    private static function elsewhere(Request $request): ?array
    {
        if (Host::normalise($request->getHost()) !== Host::normalise((string) config('core.hq_host'))) {
            return null;
        }
        $old = $request->old('email');
        $email = is_string($old) ? $old : '';
        $brokerages = $email !== '' && $request->session()->has('errors') && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            ? array_map(fn (Tenant $t): array => ['name' => (string) $t->name, 'url' => Directory::loginUrl($t, $email)], Directory::brokeragesFor($email)) : [];

        return ['finder' => 'https://'.((array) config('marketing.hosts'))[0].'/login', 'brokerages' => $brokerages];
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
            'ssoProviders' => app(SingleSignOn::class)->configured(),
            // LOGIN1: arriving from "Log in" on rightally.app, the email is already filled in.
            'email' => is_string($request->query('email')) && filter_var($request->query('email'), FILTER_VALIDATE_EMAIL) !== false
                ? mb_substr((string) $request->query('email'), 0, 190) : null,
            'elsewhere' => self::elsewhere($request),
            // QA 18 Dec (Lakshmi B079): on a brokerage's sign-in page, new agents are pointed to its Join us page.
            'joinUrl' => rescue(fn (): ?string => app(TenantContext::class)->check() && app(TenantContext::class)->current()->getAttribute('type') !== 'hq' ? '/join' : null, null, false),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));

        // SX3: the "I lost my phone" answer comes back as the session status.
        Fortify::twoFactorChallengeView(fn (Request $request) => Inertia::render('auth/two-factor-challenge', ['status' => $request->session()->get('status')]));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            // Per tenant (host), email and IP: the same email in two brokerages is two accounts.
            $throttleKey = Str::transliterate($request->getHost().'|'.Str::lower((string) $request->input(Fortify::username())).'|'.$request->ip());

            // SEC1 (24 Dec 2026): and per account from any address, so guessing from many addresses is stopped too:
            // 20 wrong tries in an hour pause sign-in to that account for the rest of the hour (the person is emailed).
            return [Limit::perMinute(5)->by($throttleKey),
                Limit::perHour(20)->by('acct|'.Str::transliterate($request->getHost().'|'.Str::lower((string) $request->input(Fortify::username()))))];
        });

        // Sprint 58 (pen-test prep): "forgot password" and "reset password" are public; cap them per address and
        // host so nobody can flood a person with reset emails or guess reset tokens. The password broker also
        // allows one email per minute per account (config/auth.php).
        RateLimiter::for('password-reset', function (Request $request) {
            return [Limit::perMinute(5)->by('pw|'.$request->getHost().'|'.$request->ip()),
                Limit::perHour(10)->by('pw-email|'.$request->getHost().'|'.Str::lower((string) $request->input('email')))];
        });
        $this->app->booted(function (): void {
            // By name, walking the routes: the name index is not refreshed yet at this point.
            foreach (Route::getRoutes()->getRoutes() as $route) {
                if (in_array($route->getName(), ['password.email', 'password.update'], true)) {
                    $route->middleware('throttle:password-reset');
                }
            }
        });

        RateLimiter::for('passkeys', function (Request $request) {
            return Limit::perMinute(10)->by(
                ($request->input('credential.id') ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });
    }
}
