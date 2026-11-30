<?php

declare(strict_types=1);

namespace Modules\Sites\Content;

use Illuminate\Support\Facades\Http;
use Modules\Core\Services\OutsideServices;
use Modules\Core\Support\SafeUrl;
use Modules\Listings\Media\PhotoTags;
use Throwable;

/**
 * CT5: a free stock photo for a blog post's hero and the picture shown when it is shared, through the provider HQ chose
 * in Outside services → Stock photos: Pexels (recommended), Pixabay or Openverse. Owner's decision, November 2026.
 *
 * - Only photos of places and homes: the search asks for rooms, homes and streets, and any photo whose description or
 *   tags mention a person is skipped. When HQ's photo tagging uses Azure or Google Vision, each candidate is also
 *   looked at and skipped if it shows people. No real person's picture is ever used.
 * - The photo is copied into the website's own media library (re-encoded, so no location data survives), with the
 *   photographer and the source named under it ("Stock photo. Photo by … on Pexels").
 * - Test mode: only RightAlly's own posts get photos, so HQ can check them; brokerages keep their branded covers.
 * - Nothing found, or the service off: the post keeps the branded cover in its own colours (CT1).
 */
final class StockPhotos
{
    public const SERVICE = 'stock_photos';

    public const SOURCES = ['pexels' => 'Pexels', 'pixabay' => 'Pixabay', 'openverse' => 'Openverse'];

    /** The largest download accepted. */
    public const MAX_BYTES = 12 * 1024 * 1024;

    /** Words that mean a person is in the photo; such photos are never used. */
    public const PEOPLE = ['person', 'persons', 'people', 'man', 'men', 'woman', 'women', 'boy', 'boys', 'girl', 'girls', 'child', 'children', 'kid', 'kids',
        'baby', 'family', 'couple', 'portrait', 'face', 'faces', 'selfie', 'hand', 'hands', 'crowd', 'team', 'lady', 'guy', 'businessman', 'businesswoman',
        'worker', 'workers', 'student', 'students', 'agent', 'realtor', 'customer', 'smiling', 'smile', 'model', 'groom', 'bride', 'senior', 'elderly', 'mother',
        'father', 'daughter', 'son', 'friends', 'human', 'adult', 'teen', 'teenager', 'handshake', 'holding'];

    /** Topic words in a title and the photo search they lead to (first match wins). {city} is the website's city. */
    private const TOPICS = [
        'kitchen' => 'modern kitchen interior',
        'bath' => 'bright bathroom interior',
        'stag|living room|decor' => 'staged living room interior',
        'backyard|garden|yard|landscap|curb appeal' => 'house front yard garden',
        'pool' => 'backyard swimming pool house',
        'moving|move in|relocat' => 'moving boxes empty room',
        'condo|apartment|townho' => 'modern townhouses street',
        'luxury|waterfront' => 'luxury home exterior',
        'invest|rental|landlord' => 'row of houses street',
        'new construction|new build|builder' => 'new construction house',
        'mortgage|rate|loan|financ|afford|budget|credit|down payment|closing cost' => 'house exterior blue sky',
        'sell|seller|listing|list your|home value|worth' => 'front porch house',
        'market|price|trend|inventory|forecast' => 'suburban neighborhood aerial',
        'downtown|city life' => '{city} skyline',
        'neighborhood|neighbourhood|community|living in|moving to|best places|area' => '{city} neighborhood street',
        'buy|buyer|first-time|first time|offer|inspection' => 'house exterior',
    ];

    /** RightAlly's own posts are for brokers and agents: offices and towns, not homes for sale. */
    private const HQ_TOPICS = [
        'recruit|agent|team|brokerage|broker' => 'modern office interior',
        'software|crm|app|platform|transaction|compliance|commission' => 'modern office desk laptop',
        'market|price|trend' => 'suburban neighborhood aerial',
    ];

    public function __construct(private readonly OutsideServices $services) {}

    /**
     * The service when photos may be used: for RightAlly's own posts in Test or Live, for brokerages only in Live.
     *
     * @return array{provider: string, mode: string, keys: array<string, string>}|null
     */
    public function service(bool $hq): ?array
    {
        $s = $this->services->active(self::SERVICE);
        if ($s === null || (! $hq && $s['mode'] !== 'live')) {
            return null;
        }

        return ['provider' => (string) $s['provider'], 'mode' => (string) $s['mode'], 'keys' => array_map('strval', (array) $s['keys'])];
    }

    /** What to search for: a place or room that suits the post, never people. */
    public static function query(string $title, string $topic, string $city, bool $hq = false): string
    {
        $text = ' '.mb_strtolower($title.' '.$topic).' ';
        foreach ($hq ? self::HQ_TOPICS + self::TOPICS : self::TOPICS as $words => $query) {
            foreach (explode('|', $words) as $w) {
                if (str_contains($text, $w)) {
                    return self::city($query, $city);
                }
            }
        }

        return $hq ? 'city skyline' : (trim($city) !== '' ? trim($city).' homes' : 'house exterior');
    }

    /** Whether a photo's words (description, tags, title) mention a person. */
    public static function showsPeople(string $text): bool
    {
        $words = preg_split('/[^a-z]+/', mb_strtolower($text)) ?: [];

        return array_intersect($words, self::PEOPLE) !== [];
    }

    /**
     * The first suitable photo for the search, skipping ones already used ($avoid: "provider:id"). Tries the search,
     * then a plainer one. Null when nothing suitable came back.
     *
     * @param  array{provider: string, mode: string, keys: array<string, string>}  $service
     * @param  array<int, string>  $avoid
     * @return array{id: string, url: string, alt: string, by: string, by_url: string, page: string, source: string, licence: string, licence_url: string}|null
     */
    public function find(array $service, string $query, array $avoid = []): ?array
    {
        foreach (array_unique([$query, 'house exterior']) as $q) {
            foreach ($this->search($service, $q) as $photo) {
                if (in_array($photo['id'], $avoid, true) || self::showsPeople($photo['alt'].' '.$photo['tags'])) {
                    continue;
                }
                if (PhotoTags::showsPeople($photo['url']) === true) {
                    continue; // HQ's photo tagging looked at it and saw people
                }
                unset($photo['tags']);

                return $photo;
            }
        }

        return null;
    }

    /** Downloads the photo (https, a public address, an image, under 12 MB); null when it could not. */
    public function download(string $url): ?string
    {
        try {
            SafeUrl::check($url);
            $r = Http::timeout(30)->withHeaders(['User-Agent' => 'RightAlly/1.0 (+https://rightally.app)'])->get($url);
            $body = $r->body();
            if ($r->failed() || $body === '' || strlen($body) > self::MAX_BYTES || ! str_starts_with((string) $r->header('Content-Type'), 'image/')) {
                return null;
            }

            return @getimagesizefromstring($body) !== false ? $body : null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * @param  array{provider: string, mode: string, keys: array<string, string>}  $service
     * @return list<array{id: string, url: string, alt: string, tags: string, by: string, by_url: string, page: string, source: string, licence: string, licence_url: string}>
     */
    private function search(array $service, string $query): array
    {
        $k = $service['keys'];
        try {
            return match ($service['provider']) {
                'pexels' => $this->pexels((string) ($k['api_key'] ?? ''), $query),
                'pixabay' => $this->pixabay((string) ($k['api_key'] ?? ''), $query),
                'openverse' => $this->openverse((string) ($k['client_id'] ?? ''), (string) ($k['client_secret'] ?? ''), $query),
                default => [],
            };
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /** @return list<array{id: string, url: string, alt: string, tags: string, by: string, by_url: string, page: string, source: string, licence: string, licence_url: string}> */
    private function pexels(string $key, string $query): array
    {
        $r = Http::timeout(20)->acceptJson()->withHeaders(['Authorization' => $key])
            ->get('https://api.pexels.com/v1/search', ['query' => $query, 'orientation' => 'landscape', 'size' => 'large', 'per_page' => 30]);
        $out = [];
        foreach ((array) $r->json('photos') as $p) {
            $src = is_array($p) ? (array) ($p['src'] ?? []) : [];
            $url = (string) ($src['original'] ?? '');
            if ($url === '' || (int) ($p['width'] ?? 0) < 1200) {
                continue;
            }
            $out[] = ['id' => 'pexels:'.(int) $p['id'], 'url' => $url.(str_contains($url, '?') ? '&' : '?').'auto=compress&cs=tinysrgb&w=1600',
                'alt' => (string) ($p['alt'] ?? ''), 'tags' => '', 'by' => (string) ($p['photographer'] ?? ''), 'by_url' => (string) ($p['photographer_url'] ?? ''),
                'page' => (string) ($p['url'] ?? 'https://www.pexels.com'), 'source' => 'Pexels', 'licence' => '', 'licence_url' => 'https://www.pexels.com/license/'];
        }

        return $out;
    }

    /** @return list<array{id: string, url: string, alt: string, tags: string, by: string, by_url: string, page: string, source: string, licence: string, licence_url: string}> */
    private function pixabay(string $key, string $query): array
    {
        $r = Http::timeout(20)->acceptJson()->get('https://pixabay.com/api/', ['key' => $key, 'q' => mb_substr($query, 0, 100), 'image_type' => 'photo',
            'orientation' => 'horizontal', 'safesearch' => 'true', 'min_width' => 1200, 'per_page' => 30]);
        $out = [];
        foreach ((array) $r->json('hits') as $h) {
            if (! is_array($h) || (string) ($h['largeImageURL'] ?? '') === '') {
                continue;
            }
            $user = (string) ($h['user'] ?? '');
            $out[] = ['id' => 'pixabay:'.(int) ($h['id'] ?? 0), 'url' => (string) $h['largeImageURL'], 'alt' => '', 'tags' => (string) ($h['tags'] ?? ''),
                'by' => $user, 'by_url' => $user !== '' ? 'https://pixabay.com/users/'.rawurlencode($user).'-'.(int) ($h['user_id'] ?? 0).'/' : '',
                'page' => (string) ($h['pageURL'] ?? 'https://pixabay.com'), 'source' => 'Pixabay', 'licence' => '', 'licence_url' => 'https://pixabay.com/service/license-summary/'];
        }

        return $out;
    }

    /**
     * Openly licensed photos, only those that may be used commercially and changed; the creator and licence are named.
     *
     * @return list<array{id: string, url: string, alt: string, tags: string, by: string, by_url: string, page: string, source: string, licence: string, licence_url: string}>
     */
    private function openverse(string $clientId, string $secret, string $query): array
    {
        $token = Http::timeout(20)->acceptJson()->asForm()->post('https://api.openverse.org/v1/auth_tokens/token/',
            ['grant_type' => 'client_credentials', 'client_id' => $clientId, 'client_secret' => $secret])->json('access_token');
        if (! is_string($token) || $token === '') {
            return [];
        }
        $r = Http::timeout(20)->acceptJson()->withToken($token)->get('https://api.openverse.org/v1/images/', ['q' => $query, 'license_type' => 'commercial,modification',
            'category' => 'photograph', 'aspect_ratio' => 'wide', 'size' => 'large', 'mature' => 'false', 'page_size' => 30]);
        $out = [];
        foreach ((array) $r->json('results') as $p) {
            if (! is_array($p) || ! str_starts_with((string) ($p['url'] ?? ''), 'https://')) {
                continue;
            }
            $tags = implode(' ', array_map(fn ($t): string => is_array($t) ? (string) ($t['name'] ?? '') : '', (array) ($p['tags'] ?? [])));
            $licence = strtoupper(trim((string) ($p['license'] ?? '')));
            $out[] = ['id' => 'openverse:'.(string) ($p['id'] ?? ''), 'url' => (string) $p['url'], 'alt' => (string) ($p['title'] ?? ''), 'tags' => $tags,
                'by' => (string) ($p['creator'] ?? ''), 'by_url' => (string) ($p['creator_url'] ?? ''), 'page' => (string) ($p['foreign_landing_url'] ?? ''),
                'source' => 'Openverse', 'licence' => trim(($licence === 'CC0' || $licence === 'PDM' ? $licence : 'CC '.$licence).' '.(string) ($p['license_version'] ?? '')),
                'licence_url' => (string) ($p['license_url'] ?? '')];
        }

        return $out;
    }

    private static function city(string $query, string $city): string
    {
        return trim(str_replace('{city}', trim($city), $query)) ?: 'house exterior';
    }
}
