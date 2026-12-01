<?php

declare(strict_types=1);

namespace Modules\Core\Identity\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * QA1: a passkey belongs to the address the person signs in at: HQ (app.rightally.app), a brokerage's back office
 * (acme-office.rightally.app) or a brokerage's own domain. It used to be fixed to the app's main address, so adding
 * one in any back office failed with "The RP ID 'app.rightally.app' is invalid for this domain". Only this exact
 * address may complete a passkey sign-in, so a passkey made in one back office never works in another.
 */
final class PasskeysForThisHost
{
    public function handle(Request $request, Closure $next): Response
    {
        $host = strtolower($request->getHost());
        if ($host !== '') {
            config(['passkeys.relying_party_id' => $host, 'passkeys.allowed_origins' => [$request->getSchemeAndHttpHost()]]);
        }

        return $next($request);
    }
}
