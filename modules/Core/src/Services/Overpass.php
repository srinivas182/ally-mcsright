<?php

declare(strict_types=1);

namespace Modules\Core\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * OpenStreetMap's public Overpass servers turn away requests that do not say who is asking (HTTP 406 since mid-2026),
 * so every Overpass call names RightAlly and the site it runs on. No person's details are sent.
 */
final class Overpass
{
    public static function http(int $timeout): PendingRequest
    {
        $site = rtrim((string) config('app.url'), '/');

        return Http::timeout($timeout)->acceptJson()->asForm()->withHeaders([
            'User-Agent' => 'RightAlly/1.0 (+'.$site.')',
            'Referer' => $site.'/',
        ]);
    }
}
