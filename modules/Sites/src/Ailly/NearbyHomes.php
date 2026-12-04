<?php

declare(strict_types=1);

namespace Modules\Sites\Ailly;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Modules\Core\Services\OutsideServices;
use Modules\Core\Services\Overpass;
use Modules\Listings\Search\ListingSearch;
use Modules\Sites\Maps;
use Throwable;

/**
 * AI-3: "homes within 3 km of here, near a Starbucks". The centre is the visitor's own location (only when they chose
 * to share it, for this one question, never kept) or a place they named (found with Mapbox). Homes for sale within the
 * distance come from the MLS search; when they name a brand or kind of place, only homes within a short walk of one
 * are kept, using the Nearby places service HQ chose (OpenStreetMap needs no key; Google Places with a key).
 */
final class NearbyHomes
{
    public const DEFAULT_MILES = 3.0;

    public const MAX_MILES = 25.0;

    public const DEFAULT_WALK_MILES = 0.5;

    public function __construct(private readonly ListingSearch $search, private readonly Maps $maps) {}

    /**
     * @param  array{place?: string|null, miles?: float|int|null, brand?: string|null, brand_within_miles?: float|int|null}  $near
     * @param  array{lat: float, lng: float}|null  $location  the visitor's location, if they shared it for this question
     * @param  array<string, mixed>  $filters  price, beds and baths from the rest of the search
     * @return array{status: string, homes: list<array<string, mixed>>, note: string|null}
     */
    public function find(int $tenantId, array $near, ?array $location, array $filters): array
    {
        $place = trim((string) ($near['place'] ?? ''));
        $centre = $place === '' || in_array(mb_strtolower($place), ['me', 'here', 'my location', 'near me'], true) ? $location : $this->geocode($place);
        if ($centre === null) {
            return ['status' => $place === '' || in_array(mb_strtolower($place), ['me', 'here', 'my location', 'near me'], true) ? 'need_location' : 'no_place', 'homes' => [], 'note' => null];
        }
        $miles = max(0.5, min(self::MAX_MILES, (float) ($near['miles'] ?? self::DEFAULT_MILES) ?: self::DEFAULT_MILES));
        $brand = trim((string) ($near['brand'] ?? ''));
        $found = $this->search->search($tenantId, array_filter([...$filters, 'near' => sprintf('%.5F,%.5F,%.2F', $centre['lat'], $centre['lng'], $miles),
            'sort' => 'distance', 'per_page' => $brand === '' ? 3 : 50], fn ($v): bool => $v !== null && $v !== ''));
        $homes = $found['results'];
        if ($brand === '') {
            return ['status' => 'ok', 'homes' => array_slice($homes, 0, 3), 'note' => null];
        }
        $points = $this->places($centre['lat'], $centre['lng'], (int) round(($miles + 1) * 1609.344), $brand);
        if ($points === null) {
            return ['status' => 'no_places_service', 'homes' => array_slice($homes, 0, 3), 'note' => null];
        }
        $walk = max(0.1, min(3.0, (float) ($near['brand_within_miles'] ?? self::DEFAULT_WALK_MILES) ?: self::DEFAULT_WALK_MILES));
        $kept = [];
        foreach ($homes as $h) {
            if (! is_numeric($h['latitude'] ?? null) || ! is_numeric($h['longitude'] ?? null)) {
                continue;
            }
            $best = null;
            foreach ($points as $p) {
                $d = ListingSearch::miles((float) $h['latitude'], (float) $h['longitude'], $p['lat'], $p['lng']);
                if ($d <= $walk && ($best === null || $d < $best['miles'])) {
                    $best = ['miles' => $d, 'name' => $p['name']];
                }
            }
            if ($best !== null) {
                $kept[] = $h + ['nearby' => round($best['miles'], 1) <= 0.1 ? 'Next to '.$best['name'] : number_format($best['miles'], 1).' mi to '.$best['name']];
            }
            if (count($kept) === 3) {
                break;
            }
        }

        return ['status' => $kept === [] ? 'none_near_brand' : 'ok', 'homes' => $kept, 'note' => null];
    }

    /** @return array{lat: float, lng: float}|null a named place, address or ZIP in the US, through Mapbox */
    public function geocode(string $place): ?array
    {
        $token = $this->maps->token();
        if ($token === null || mb_strlen($place) > 160) {
            return null;
        }

        return Cache::remember('ailly-geo:'.md5(mb_strtolower($place)), now()->addDays(7), function () use ($place, $token): ?array {
            try {
                $r = Http::timeout(8)->acceptJson()->get('https://api.mapbox.com/search/geocode/v6/forward', ['q' => $place, 'country' => 'us', 'limit' => 1, 'access_token' => $token]);
                $c = $r->json('features.0.geometry.coordinates');

                return $r->successful() && is_array($c) && is_numeric($c[0] ?? null) && is_numeric($c[1] ?? null) ? ['lat' => (float) $c[1], 'lng' => (float) $c[0]] : null;
            } catch (Throwable) {
                return null;
            }
        });
    }

    /**
     * Places of one brand or kind ("Starbucks", "McDonald's", "coffee", "gym") around a point, through the Nearby
     * places service; null when none is switched on (or it did not answer).
     *
     * @return list<array{lat: float, lng: float, name: string}>|null
     */
    public function places(float $lat, float $lng, int $meters, string $brand): ?array
    {
        $service = app(OutsideServices::class)->active('nearby_places');
        if ($service === null) {
            return null;
        }
        $key = 'ailly-brand:'.$service['provider'].':'.md5(sprintf('%.3F,%.3F,%d,%s', $lat, $lng, $meters, mb_strtolower($brand)));

        return Cache::remember($key, now()->addDay(), function () use ($service, $lat, $lng, $meters, $brand): ?array {
            try {
                return match ($service['provider']) {
                    'osm' => $this->overpass((string) ($service['keys']['host'] ?? ''), $lat, $lng, $meters, $brand),
                    'google_places' => $this->google((string) ($service['keys']['api_key'] ?? ''), $lat, $lng, $meters, $brand),
                    default => null,
                };
            } catch (Throwable $e) {
                report($e);

                return null;
            }
        });
    }

    /** @return list<array{lat: float, lng: float, name: string}>|null */
    private function overpass(string $host, float $lat, float $lng, int $meters, string $brand): ?array
    {
        if (! str_starts_with($host, 'https://')) {
            return null;
        }
        // A kind of place ("coffee", "gym") or a brand name, matched on the brand and name tags, ignoring case.
        $kinds = ['coffee' => '["amenity"="cafe"]', 'cafe' => '["amenity"="cafe"]', 'gym' => '["leisure"="fitness_centre"]', 'park' => '["leisure"="park"]',
            'grocery' => '["shop"="supermarket"]', 'supermarket' => '["shop"="supermarket"]', 'school' => '["amenity"="school"]', 'pharmacy' => '["amenity"="pharmacy"]',
            'restaurant' => '["amenity"="restaurant"]', 'fast food' => '["amenity"="fast_food"]', 'hospital' => '["amenity"="hospital"]'];
        $at = sprintf('(around:%d,%.6F,%.6F)', min($meters, 45000), $lat, $lng);
        $kind = $kinds[mb_strtolower($brand)] ?? null;
        $safe = preg_quote(str_replace(['"', '\\'], '', mb_substr($brand, 0, 60)), '/');
        $q = '[out:json][timeout:25];('.($kind !== null ? 'nwr'.$kind.$at.';'
            : 'nwr["brand"~"'.$safe.'",i]'.$at.';nwr["name"~"'.$safe.'",i]'.$at.';').');out center tags 200;';
        $r = Overpass::http(30)->post($host, ['data' => $q]);
        $elements = $r->json('elements');
        if ($r->failed() || ! is_array($elements)) {
            return null;
        }
        $out = [];
        foreach ($elements as $e) {
            $plat = is_array($e) ? ($e['lat'] ?? $e['center']['lat'] ?? null) : null;
            $plng = is_array($e) ? ($e['lon'] ?? $e['center']['lon'] ?? null) : null;
            if (is_numeric($plat) && is_numeric($plng)) {
                $out[] = ['lat' => (float) $plat, 'lng' => (float) $plng, 'name' => (string) ($e['tags']['name'] ?? $e['tags']['brand'] ?? $brand)];
            }
        }

        return $out;
    }

    /** @return list<array{lat: float, lng: float, name: string}>|null */
    private function google(string $key, float $lat, float $lng, int $meters, string $brand): ?array
    {
        if ($key === '') {
            return null;
        }
        $r = Http::timeout(20)->acceptJson()->withHeaders(['X-Goog-Api-Key' => $key, 'X-Goog-FieldMask' => 'places.displayName,places.location'])
            ->post('https://places.googleapis.com/v1/places:searchText', ['textQuery' => mb_substr($brand, 0, 60), 'pageSize' => 20,
                'locationBias' => ['circle' => ['center' => ['latitude' => $lat, 'longitude' => $lng], 'radius' => (float) min($meters, 50000)]]]);
        if ($r->failed()) {
            return null;
        }
        $out = [];
        foreach ((array) $r->json('places', []) as $p) {
            if (is_array($p) && is_numeric($p['location']['latitude'] ?? null) && is_numeric($p['location']['longitude'] ?? null)) {
                $out[] = ['lat' => (float) $p['location']['latitude'], 'lng' => (float) $p['location']['longitude'], 'name' => (string) ($p['displayName']['text'] ?? $brand)];
            }
        }

        return $out;
    }
}
