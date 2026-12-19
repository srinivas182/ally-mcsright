<?php

declare(strict_types=1);

namespace Modules\Sites\Content;

/**
 * Social media and listing-portal profiles for a brokerage or an agent (owner's request, Dec 2026). Links are kept
 * only when they point at that network's own site over https, so a profile link can never send a visitor somewhere
 * else (or run script). People can type a whole link, a link without "https://", or an @handle for the networks
 * that use one.
 */
final class SocialLinks
{
    /** Network => what visitors see, in the order the icons are shown. */
    public const NETWORKS = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube', 'tiktok' => 'TikTok',
        'x' => 'X', 'zillow' => 'Zillow', 'realtor' => 'Realtor.com', 'google' => 'Google'];

    /** The sites each network's links may point to. */
    private const HOSTS = ['facebook' => ['facebook.com', 'fb.com'], 'instagram' => ['instagram.com'], 'linkedin' => ['linkedin.com'],
        'youtube' => ['youtube.com', 'youtu.be'], 'tiktok' => ['tiktok.com'], 'x' => ['x.com', 'twitter.com'], 'zillow' => ['zillow.com'],
        'realtor' => ['realtor.com'], 'google' => ['google.com', 'g.page', 'goo.gl', 'maps.app.goo.gl']];

    /** Networks where "@name" is enough. */
    private const HANDLES = ['instagram' => 'https://www.instagram.com/', 'tiktok' => 'https://www.tiktok.com/@', 'x' => 'https://x.com/'];

    /**
     * @param  mixed  $in  network => link, as typed
     * @return array<string, string> network => https link, only the good ones, in NETWORKS order
     */
    public static function clean(mixed $in): array
    {
        $in = is_array($in) ? $in : [];
        $out = [];
        foreach (array_keys(self::NETWORKS) as $k) {
            $url = self::one($k, $in[$k] ?? null);
            if ($url !== null) {
                $out[$k] = $url;
            }
        }

        return $out;
    }

    /** An example link people can copy the shape of (for the message when a link is refused). */
    public static function example(string $network): string
    {
        return isset(self::HANDLES[$network]) ? '@yourname or '.self::HANDLES[$network].'yourname' : 'https://www.'.(self::HOSTS[$network][0] ?? 'example.com').'/yourname';
    }

    public static function one(string $network, mixed $value): ?string
    {
        if (! is_string($value) || ! isset(self::HOSTS[$network])) {
            return null;
        }
        $v = trim($value);
        if ($v === '' || mb_strlen($v) > 290 || preg_match('/[\s"<>\\\\]/', $v) === 1) {
            return null;
        }
        if (str_starts_with($v, '@') && isset(self::HANDLES[$network])) {
            $handle = substr($v, 1);

            return preg_match('/^[A-Za-z0-9._]{1,40}$/', $handle) === 1 ? self::HANDLES[$network].$handle : null;
        }
        if (preg_match('#^https?://#i', $v) !== 1) {
            $v = 'https://'.$v;
        }
        $v = preg_replace('#^http://#i', 'https://', $v) ?? $v;
        $host = strtolower((string) parse_url($v, PHP_URL_HOST));
        foreach (self::HOSTS[$network] as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.'.$allowed)) {
                return $v;
            }
        }

        return null;
    }
}
