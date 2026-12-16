<?php

declare(strict_types=1);

namespace Modules\Core\Identity\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Which address a passkey belongs to.
 *
 * QA1: it used to be fixed to the app's main address, so adding one in a back office failed ("The RP ID … is invalid
 * for this domain").
 *
 * 16 Dec 2026 (owner's decision): one passkey for all of a brokerage's RightAlly addresses. A passkey made at
 * acme-office.rightally.app also signs in at acme.rightally.app, so people never need to know which address they made
 * it at. Every address under the platform domain (rightally.app) shares it, and the browser only offers the passkeys
 * the person has. Each brokerage keeps its own people and passkeys, so a passkey from one brokerage is still refused at
 * another ("Passkey not recognized"). HQ and a brokerage's own domain keep their own exact address.
 */
final class PasskeysForThisHost
{
    public function handle(Request $request, Closure $next): Response
    {
        $host = strtolower($request->getHost());
        if ($host !== '') {
            config(['passkeys.relying_party_id' => self::relyingParty($host), 'passkeys.allowed_origins' => [$request->getSchemeAndHttpHost()]]);
        }

        return $next($request);
    }

    /** The address a passkey made or used at this host belongs to. */
    public static function relyingParty(string $host): string
    {
        $host = strtolower($host);
        $platform = strtolower(trim((string) config('core.platform_domain', ''), '.'));
        $hq = strtolower((string) config('core.hq_host', ''));

        return $platform !== '' && $host !== $hq && str_ends_with($host, '.'.$platform) ? $platform : $host;
    }
}
