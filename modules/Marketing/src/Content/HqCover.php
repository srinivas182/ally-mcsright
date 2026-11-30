<?php

declare(strict_types=1);

namespace Modules\Marketing\Content;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Support\Connections;
use Modules\Sites\Content\MediaLibrary;
use Modules\Sites\Content\StockPhotos;
use stdClass;
use Throwable;

/**
 * CT5: the top picture of one of RightAlly's own blog posts: a free stock photo (offices, towns and homes, never
 * people), saved on our storage as WebP at 1600 and 800 px with its photographer and source, and also used for the
 * picture shown when the post is shared. Works in Test and Live, so HQ sees photos before brokerages get them.
 */
final class HqCover
{
    public const SIZES = [1600, 800];

    public function __construct(private readonly StockPhotos $stock) {}

    /** Adds a photo to the post when it has none; true when one was added. */
    public function add(string $locale, string $slug, string $city = ''): bool
    {
        $table = DB::connection(Connections::control())->table('marketing_posts');
        $post = $table->clone()->where('locale', $locale)->where('slug', $slug)->first();
        $service = $this->stock->service(true);
        if ($post === null || ($post->cover ?? null) !== null || $service === null) {
            return false;
        }
        try {
            $used = $table->clone()->whereNotNull('cover')->latest('id')->limit(500)->pluck('cover')
                ->map(fn ($c): string => (string) (json_decode((string) $c, true)['id'] ?? ''))->filter()->values()->all();
            $photo = $this->stock->find($service, StockPhotos::query((string) $post->title, '', $city, true), $used);
            $bytes = $photo !== null ? $this->stock->download($photo['url']) : null;
            $img = $bytes !== null ? @imagecreatefromstring($bytes) : false;
            if ($photo === null || $img === false) {
                return false;
            }
            $path = 'marketing/covers/'.Str::ulid();
            [$w, $h] = [imagesx($img), imagesy($img)];
            foreach (self::SIZES as $width) {
                $tw = min($width, $w);
                $scaled = imagescale($img, $tw, max(1, (int) round($h * $tw / $w)), IMG_BICUBIC);
                if ($scaled === false) {
                    return false;
                }
                imagepalettetotruecolor($scaled);
                ob_start();
                imagewebp($scaled, null, 82);
                Storage::disk(MediaLibrary::disk())->put($path.'-'.$width.'.webp', (string) ob_get_clean(),
                    ['visibility' => 'public', 'CacheControl' => 'public, max-age=31536000, immutable', 'ContentType' => 'image/webp']);
            }
            $alt = trim($photo['alt']) !== '' && ! StockPhotos::showsPeople($photo['alt']) ? $photo['alt'] : 'Photo for '.$post->title;
            $cover = ['path' => $path, 'width' => $w, 'height' => $h, 'alt' => mb_substr($alt, 0, 250)]
                + array_intersect_key($photo, array_flip(['id', 'by', 'by_url', 'page', 'source', 'licence', 'licence_url']));
            $table->clone()->where('id', $post->id)->update(['cover' => json_encode($cover, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
            app(AuditLogger::class)->record('marketing.post.cover', metadata: ['post' => (string) $post->ulid, 'photo' => $photo['id']], severity: 'info');

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * A post's cover for the page: the picture's addresses, alt text and credit; null when it has none.
     *
     * @return array{hero: string, card: string, alt: string, width: int, height: int, credit: array<string, string>, path: string}|null
     */
    public static function for(stdClass $post): ?array
    {
        $c = json_decode((string) ($post->cover ?? ''), true);
        if (! is_array($c) || ! is_string($c['path'] ?? null)) {
            return null;
        }

        return ['hero' => MediaLibrary::publicUrl($c['path'].'-1600.webp'), 'card' => MediaLibrary::publicUrl($c['path'].'-800.webp'), 'alt' => (string) ($c['alt'] ?? ''),
            'width' => (int) ($c['width'] ?? 1600), 'height' => (int) ($c['height'] ?? 900), 'path' => $c['path'],
            'credit' => array_map('strval', array_intersect_key($c, array_flip(['id', 'by', 'by_url', 'page', 'source', 'licence', 'licence_url'])))];
    }
}
