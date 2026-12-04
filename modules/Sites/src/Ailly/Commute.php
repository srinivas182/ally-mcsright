<?php

declare(strict_types=1);

namespace Modules\Sites\Ailly;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Modules\Sites\Maps;
use Throwable;

/**
 * AI-8: "how long is the drive to downtown?" on a home's page. Mapbox driving directions from the home to the place the
 * visitor named (typical traffic), rounded, and always called an estimate. Only the home's point and the place's name
 * leave RightAlly; nothing about the visitor.
 */
final class Commute
{
    public function __construct(private readonly Maps $maps, private readonly NearbyHomes $nearby) {}

    /** @return array{minutes: int, miles: float}|null */
    public function drive(float $lat, float $lng, string $to): ?array
    {
        $token = $this->maps->token();
        $place = $this->nearby->geocode($to);
        if ($token === null || $place === null) {
            return null;
        }
        $path = sprintf('%.5f,%.5f;%.5f,%.5f', $lng, $lat, $place['lng'], $place['lat']);

        return Cache::remember('ailly-drive:'.md5($path), now()->addDay(), function () use ($path, $token): ?array {
            try {
                $r = Http::timeout(8)->acceptJson()->get('https://api.mapbox.com/directions/v5/mapbox/driving-traffic/'.$path, ['overview' => 'false', 'access_token' => $token]);
                $s = $r->json('routes.0.duration');
                $m = $r->json('routes.0.distance');

                return $r->successful() && is_numeric($s) && is_numeric($m) ? ['minutes' => max(1, (int) round((float) $s / 60)), 'miles' => round((float) $m / 1609.344, 1)] : null;
            } catch (Throwable) {
                return null;
            }
        });
    }

    /** The sentence added to the answer.
     *
     * @param  array{minutes: int, miles: float}|null  $drive
     */
    public static function sentence(string $to, ?array $drive): string
    {
        return $drive === null
            ? 'I couldn\'t work out the drive to '.$to.' just now; an agent can help with commute times.'
            : sprintf('Driving to %s takes about %d minutes (%s miles) with typical traffic. That\'s an estimate; times change through the day.', $to, $drive['minutes'], rtrim(rtrim(number_format($drive['miles'], 1), '0'), '.'));
    }
}
