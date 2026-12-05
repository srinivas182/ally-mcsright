<?php

declare(strict_types=1);

namespace Modules\Sites\Content;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Ads\Studio\Designer;
use Modules\Ads\Studio\Render\StudioRenderer;
use Modules\Sites\Models\Site;
use Modules\Sites\Models\SiteMedia;
use Modules\Sites\Models\SitePost;
use Throwable;

/**
 * CT1: a cover image for a blog post that has none, in the website's own colours: the post's title, its topic and the
 * brokerage's name over a quiet roofline pattern. No photos of people or homes, so nothing can be mistaken for a real
 * listing and nobody's picture is used. It is drawn once (the same renderer as Ally Studio) and saved in the website's
 * media library, so it is also the picture shown when the post is shared.
 */
final class PostCover
{
    public const WIDTH = 1600;

    public const HEIGHT = 900;

    public function __construct(private readonly StudioRenderer $renderer, private readonly MediaLibrary $media, private readonly StockPhotos $stock) {}

    /**
     * Gives the post a cover: a stock photo of a home, room or street when HQ has switched stock photos on (CT5), else
     * one drawn in the website's colours. Returns false when it could not (the post simply has no cover).
     */
    public function add(Site $site, SitePost $post, User $by): bool
    {
        if ($post->cover_media !== null && $post->cover_media !== '') {
            return false;
        }
        if ($this->addPhoto($site, $post, $by)) {
            return true;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'cover');
        try {
            $png = $this->renderer->render(self::html($site, $post), self::WIDTH, self::HEIGHT);
            if ($tmp === false || $png === '' || file_put_contents($tmp, $png) === false) {
                return false;
            }
            $file = new UploadedFile($tmp, 'cover.png', 'image/png', null, true);
            $media = $this->media->store($site, $file, 'Cover image: '.$post->title, $by);
            $post->forceFill(['cover_media' => $media->ulid])->save();

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        } finally {
            if (is_string($tmp) && is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /** CT5: a stock photo as the cover, not one the website already used. */
    private function addPhoto(Site $site, SitePost $post, User $by): bool
    {
        $media = $this->stockPhoto($site, (string) $post->title, (string) $post->category, $by);
        if ($media === null) {
            return false;
        }
        $post->forceFill(['cover_media' => $media->ulid])->save();

        return true;
    }

    /**
     * A stock photo (homes, rooms, streets; never people) saved in the website's media library with its credit, one
     * the website has not used before. Null when stock photos are off or none was found. Also used for drafts waiting
     * for approval, so the broker sees the photo before it goes out (Dec 2026).
     */
    public function stockPhoto(Site $site, string $title, string $topic, User $by): ?SiteMedia
    {
        $service = $this->stock->service(false);
        if ($service === null) {
            return null;
        }
        try {
            $info = (array) $site->info;
            $used = SiteMedia::query()->where('site_id', $site->id)->whereNotNull('credit')->latest('id')->limit(500)->pluck('credit')
                ->map(fn ($c): string => is_array($c) ? (string) ($c['id'] ?? '') : '')->filter()->values()->all();
            $photo = $this->stock->find($service, StockPhotos::query($title, $topic, (string) ($info['city'] ?? '')), $used);
            $bytes = $photo !== null ? $this->stock->download($photo['url']) : null;
            if ($photo === null || $bytes === null) {
                return null;
            }
            $alt = trim($photo['alt']) !== '' && ! StockPhotos::showsPeople($photo['alt']) ? $photo['alt'] : 'Photo for '.$title;
            $credit = array_intersect_key($photo, array_flip(['id', 'by', 'by_url', 'page', 'source', 'licence', 'licence_url']));

            return $this->media->storeStock($site, $bytes, $alt, $credit, $by);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** The cover as a self-contained page (no scripts, bundled fonts). */
    public static function html(Site $site, SitePost $post, int $width = self::WIDTH, int $height = self::HEIGHT): string
    {
        $brand = (array) $site->brand;
        $info = (array) $site->info;

        return self::card(['name' => $site->displayName(), 'title' => (string) $post->title,
            'topic' => trim((string) $post->category) !== '' ? (string) $post->category : 'Guide',
            'area' => trim((string) ($info['area'] ?? '')) ?: (trim((string) ($info['city'] ?? '')) ?: $site->displayName()),
            'primary' => (string) ($brand['primary'] ?? ''), 'accent' => (string) ($brand['accent'] ?? '')], $width, $height);
    }

    /**
     * CT4: the same design for any page (also RightAlly's own posts) and any size: a wide cover, or the square picture
     * social networks show.
     *
     * CT5: with a photo (a data: address, so the renderer needs no network), the photo fills the picture and the title
     * sits on a dark band in the website's colour, so it stays readable on any photo.
     *
     * @param  array{name: string, title: string, topic: string, area: string, primary: string, accent: string, photo?: string}  $o
     */
    public static function card(array $o, int $width = self::WIDTH, int $height = self::HEIGHT): string
    {
        if (str_starts_with((string) ($o['photo'] ?? ''), 'data:image/')) {
            return self::photoCard($o, $width, $height);
        }
        $primary = self::colour($o['primary'], '#1d4ed8');
        $accent = self::colour($o['accent'], '#0f172a');
        $len = mb_strlen($o['title']);
        $scale = $width / self::WIDTH;
        $size = (int) round(($len > 70 ? 76 : ($len > 45 ? 92 : 108)) * ($height > $width * 0.8 ? 1.15 : 1) * $scale);
        $pad = (int) round(($height > $width * 0.8 ? 80 : 96) * $scale);
        $roofs = '';
        for ($i = 0; $i < 9; $i++) {
            $x = (int) round((760 + $i * 110) * $scale);
            $y = $height - (int) round((300 + ($i % 3) * 70) * $scale);
            $w = (int) round(110 * $scale);
            $roofs .= '<path d="M'.$x.' '.($height + 10).'V'.($y + (int) round(90 * $scale)).'L'.($x + intdiv($w, 2)).' '.$y.'L'.($x + $w).' '.($y + (int) round(90 * $scale)).'V'.($height + 10).'" />';
        }

        return '<!doctype html><html><head><meta charset="utf-8"><style>'.Designer::fontFaces()
            .'*{margin:0;box-sizing:border-box}html,body{width:'.$width.'px;height:'.$height.'px;overflow:hidden}'
            .'body{font-family:"Inter Tight",sans-serif;color:#fff;background:linear-gradient(135deg,'.$primary.' 0%,'.$accent.' 100%);position:relative}'
            .'svg{position:absolute;inset:0;opacity:.13}svg path{fill:none;stroke:#fff;stroke-width:'.max(3, (int) round(6 * $scale)).';stroke-linejoin:round}'
            .'.in{position:absolute;inset:'.$pad.'px '.(int) round($pad * 1.15).'px;display:flex;flex-direction:column;justify-content:space-between}'
            .'.who{font:600 '.(int) round(30 * $scale).'px/1.2 "Inter Tight";opacity:.92}'
            .'.topic{display:inline-block;margin-bottom:'.(int) round(28 * $scale).'px;padding:'.(int) round(10 * $scale).'px '.(int) round(22 * $scale).'px;border:2px solid rgba(255,255,255,.55);border-radius:999px;font:500 '.(int) round(24 * $scale).'px/1 "Inter Tight"}'
            .'h1{font:800 '.$size.'px/1.04 "Bricolage Grotesque";letter-spacing:-.02em}'
            .'.area{font:500 '.(int) round(26 * $scale).'px/1 "Inter Tight";opacity:.85}</style></head><body>'
            .'<svg viewBox="0 0 '.$width.' '.$height.'" aria-hidden="true">'.$roofs.'</svg>'
            .'<div class="in"><div class="who">'.e($o['name']).'</div>'
            .'<div><div class="topic">'.e($o['topic']).'</div><h1>'.e($o['title']).'</h1></div>'
            .'<div class="area">'.e($o['area']).'</div></div></body></html>';
    }

    /** @param  array{name: string, title: string, topic: string, area: string, primary: string, accent: string, photo?: string}  $o */
    private static function photoCard(array $o, int $width, int $height): string
    {
        $primary = self::colour($o['primary'], '#1d4ed8');
        $accent = self::colour($o['accent'], '#0f172a');
        $len = mb_strlen($o['title']);
        $scale = $width / self::WIDTH;
        $square = $height > $width * 0.8;
        $size = (int) round(($len > 70 ? 58 : ($len > 45 ? 68 : 80)) * ($square ? 1.25 : 1) * $scale);
        $pad = (int) round(($square ? 70 : 80) * $scale);

        return '<!doctype html><html><head><meta charset="utf-8"><style>'.Designer::fontFaces()
            .'*{margin:0;box-sizing:border-box}html,body{width:'.$width.'px;height:'.$height.'px;overflow:hidden}'
            .'body{font-family:"Inter Tight",sans-serif;color:#fff;position:relative;background:'.$accent.' url("'.($o['photo'] ?? '').'") center/cover no-repeat}'
            .'.shade{position:absolute;inset:0;background:linear-gradient(180deg,rgba(0,0,0,.05) 0%,rgba(0,0,0,.15) 40%,'.$accent.'EE 78%,'.$accent.' 100%)}'
            .'.who{position:absolute;top:'.$pad.'px;left:'.$pad.'px;padding:'.(int) round(12 * $scale).'px '.(int) round(22 * $scale).'px;border-radius:999px;background:'.$primary.';font:600 '.(int) round(26 * $scale).'px/1.1 "Inter Tight"}'
            .'.in{position:absolute;left:'.$pad.'px;right:'.$pad.'px;bottom:'.$pad.'px}'
            .'.topic{margin-bottom:'.(int) round(18 * $scale).'px;font:600 '.(int) round(24 * $scale).'px/1 "Inter Tight";opacity:.9}'
            .'h1{font:800 '.$size.'px/1.06 "Bricolage Grotesque";letter-spacing:-.02em;text-shadow:0 2px 18px rgba(0,0,0,.35)}'
            .'.area{margin-top:'.(int) round(20 * $scale).'px;font:500 '.(int) round(24 * $scale).'px/1 "Inter Tight";opacity:.85}</style></head><body>'
            .'<div class="shade"></div><div class="who">'.e($o['name']).'</div>'
            .'<div class="in"><div class="topic">'.e($o['topic']).'</div><h1>'.e($o['title']).'</h1><div class="area">'.e($o['area']).'</div></div></body></html>';
    }

    /** CT5: a stored image as a data: address for card(), or null when it cannot be read. */
    public static function dataUri(string $path): ?string
    {
        try {
            $bytes = Storage::disk(MediaLibrary::disk())->get($path);

            return is_string($bytes) && $bytes !== '' ? 'data:image/webp;base64,'.base64_encode($bytes) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** CT4: draws the card as a JPEG (Instagram takes only JPEG), or returns null when it cannot. */
    public function jpeg(string $html, int $width, int $height): ?string
    {
        try {
            $png = $this->renderer->render($html, $width, $height);
            $img = $png !== '' ? @imagecreatefromstring($png) : false;
            if ($img === false) {
                return null;
            }
            ob_start();
            imagejpeg($img, null, 88);

            return (string) ob_get_clean();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private static function colour(string $value, string $fallback): string
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', $value) === 1 ? $value : $fallback;
    }
}
