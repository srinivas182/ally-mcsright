<?php

declare(strict_types=1);

namespace Modules\Core\Security\Http;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Security\Shield;
use Symfony\Component\HttpFoundation\Response;

/**
 * SEC1 (24 Dec 2026): the first thing every request meets, office and websites alike. A blocked address gets a short
 * "paused" page; a trap address (only scanners ask for those) blocks the asker and gets "not found".
 */
final class ShieldGate
{
    public function __construct(private readonly Shield $shield) {}

    public function handle(Request $request, Closure $next): Response
    {
        $ip = (string) $request->ip();
        if ($request->path() === 'up') {
            return $next($request); // the health check, from the load balancer
        }
        if ($this->shield->isBlocked($ip)) {
            $this->shield->refused($ip);

            return response(self::PAUSED, 403, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
        }
        if (Shield::isTrap($request->path())) {
            $this->shield->block($ip, 'Asked for a trap address: /'.mb_substr($request->path(), 0, 80));

            return response('Not found', 404, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
        }

        return $next($request);
    }

    private const PAUSED = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        .'<title>Access paused</title></head><body style="font-family:system-ui,sans-serif;max-width:34rem;margin:15vh auto;padding:0 1.5rem;line-height:1.5;color:#1f2937">'
        .'<h1 style="font-size:1.4rem">Access from your network is paused</h1><p>For everyone\'s safety, we paused access from this internet address after '
        .'activity that looked like an attack. It opens again by itself within a day.</p><p>If you think this is a mistake, email '
        .'<a href="mailto:support@rightally.io">support@rightally.io</a> and say what you were doing.</p></body></html>';
}
