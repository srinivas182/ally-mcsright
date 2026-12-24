<?php

declare(strict_types=1);

namespace Modules\Core\Security\Http;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Impersonation;
use Symfony\Component\HttpFoundation\Response;

/**
 * SEC1 (24 Dec 2026): keeps a signed-in session in the hands of the person who signed in.
 *
 * - A stolen session: if the browser or the country changes in the middle of a session, it is ended and the person
 *   signs in again (with their passkey or second step). A session cookie copied to another machine stops working.
 * - Left signed in: owners, HQ staff and anyone with money access are signed out after admin_idle_minutes without
 *   using RightAlly ("Remember me" included). Background checks (new notifications) do not count as using it.
 */
final class GuardSession
{
    /** Cloudflare's "unknown" and "Tor" country codes: not a real country, so never compared. */
    private const NO_COUNTRY = ['', 'XX', 'T1'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User || ! $request->hasSession() || $request->session()->has(Impersonation::SESSION)) {
            return $next($request);
        }
        $session = $request->session();

        // The browser without its version numbers, so a browser update does not sign anyone out.
        $browser = hash('sha256', (string) preg_replace('/[\d._]+/', '', (string) $request->userAgent()));
        $country = strtoupper((string) $request->header('CF-IPCountry', ''));
        $seenBrowser = $session->get('shield.ua');
        $seenCountry = (string) $session->get('shield.cc', '');
        if (is_string($seenBrowser) && $seenBrowser !== $browser) {
            return $this->end($request, $user, 'browser changed', 'For your safety we signed you out: your session was opened in another browser. Please sign in again.');
        }
        if (! in_array($seenCountry, self::NO_COUNTRY, true) && ! in_array($country, self::NO_COUNTRY, true) && $seenCountry !== $country) {
            return $this->end($request, $user, 'country changed', 'For your safety we signed you out: your session moved to another country. Please sign in again.');
        }
        $session->put('shield.ua', $browser);
        if (! in_array($country, self::NO_COUNTRY, true)) {
            $session->put('shield.cc', $country);
        }

        if (! $session->has('shield.admin')) {
            $session->put('shield.admin', $user->isKind(UserKind::HqStaff, UserKind::Owner) || Gate::forUser($user)->allows('finance.ledger.view'));
        }
        if ($session->get('shield.admin') === true && (int) config('core.admin_idle_minutes', 60) > 0) { // 0: off
            $idle = max(5, (int) config('core.admin_idle_minutes', 60)) * 60;
            $seen = (int) $session->get('shield.seen', 0);
            if ($seen > 0 && now()->getTimestamp() - $seen > $idle) {
                return $this->end($request, $user, 'idle', 'You were signed out after '.intdiv($idle, 60).' minutes without using RightAlly. Please sign in again.');
            }
            // A page someone opened counts; a background check (JSON without Inertia) does not.
            if ($request->header('X-Inertia') !== null || ! $request->expectsJson()) {
                $session->put('shield.seen', now()->getTimestamp());
            }
        }

        return $next($request);
    }

    private function end(Request $request, User $user, string $why, string $message): Response
    {
        app(AuditLogger::class)->record('core.security.session_ended', $user, metadata: ['why' => $why], severity: $why === 'idle' ? 'info' : 'warning');
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->flash('status', $message);

        return $request->expectsJson() && $request->header('X-Inertia') === null
            ? response()->json(['message' => $message], 401)
            : redirect('/login');
    }
}
