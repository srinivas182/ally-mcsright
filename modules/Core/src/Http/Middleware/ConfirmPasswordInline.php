<?php

declare(strict_types=1);

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;

/**
 * UX1: asking for the password again no longer throws away what someone typed. When a form in the app (an Inertia
 * request that changes something) needs a fresh password, the person stays on the page: a small "Confirm your password"
 * box opens over it and, once confirmed, the same form is sent again with everything they typed. Links and downloads
 * (GET) still go to the full "Confirm your password" page, as before.
 */
final class ConfirmPasswordInline extends RequirePassword
{
    /** The error key the page's password box listens for. */
    public const KEY = 'confirm_password';

    /** When this session signed in (set on every real sign-in, not "log in as"). */
    public const SIGNED_IN = 'auth.signed_in_at';

    /**
     * QA 15 Dec (Deeksha B013): adding a passkey in the first minutes after signing in counts as confirmed: the
     * person has just proved who they are (and may have signed in with a link, so has no password to type).
     */
    private const FRESH_SIGN_IN_ROUTES = ['passkey.registration-options', 'passkey.store'];

    private const FRESH_SECONDS = 900;

    /**
     * @param  Request  $request
     */
    public function handle($request, Closure $next, $redirectToRoute = null, $passwordTimeoutSeconds = null)
    {
        if (in_array($request->route()?->getName(), self::FRESH_SIGN_IN_ROUTES, true) && $request->hasSession()
            && time() - (int) $request->session()->get(self::SIGNED_IN, 0) < self::FRESH_SECONDS) {
            return $next($request);
        }
        if ($request->header('X-Inertia') !== null && ! $request->isMethod('GET') && $this->shouldConfirmPassword($request, $passwordTimeoutSeconds === null ? null : (int) $passwordTimeoutSeconds)) {
            return back()->withErrors([self::KEY => 'Please confirm your password to continue.']);
        }

        return parent::handle($request, $next, $redirectToRoute, $passwordTimeoutSeconds);
    }
}
