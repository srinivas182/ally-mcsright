<?php

declare(strict_types=1);

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Tells the browser which scripts and styles to start loading early (the "Link" header), kept short.
 *
 * 19 Dec 2026 (Bluebonnet office login, Dinakar BUG-026): Laravel's own version lists every file with the full address,
 * so on a long brokerage address (bluebonnet-qa-realty-office.rightally.app) and a page with many files the header
 * passed 8 KB. Apache refuses a header that long (ResponseFieldSize) and the person saw "not found" on a full page load,
 * while clicks inside the app (which send no such header) worked. Now the files are listed by path only, and the
 * list stops before 6 KB; the page still loads everything it needs, the rest is just not started early.
 */
final class PreloadLinks
{
    public const MAX_BYTES = 6000;

    public function handle(Request $request, Closure $next): SymfonyResponse
    {
        $response = $next($request);
        if ($response instanceof Response && Vite::preloadedAssets() !== []) {
            $header = self::header(Vite::preloadedAssets());
            if ($header !== '') {
                $response->header('Link', $header, false);
            }
        }

        return $response;
    }

    /** @param  array<string, list<string>>  $assets  address => attributes, as Vite gives them */
    public static function header(array $assets): string
    {
        $parts = [];
        $length = 0;
        foreach ($assets as $url => $attributes) {
            $path = (string) preg_replace('#^https?://[^/]+#i', '', (string) $url);
            $part = '<'.($path !== '' ? $path : '/').'>; '.implode('; ', $attributes);
            if ($length + strlen($part) + 2 > self::MAX_BYTES) {
                break;
            }
            $parts[] = $part;
            $length += strlen($part) + 2;
        }

        return implode(', ', $parts);
    }
}
