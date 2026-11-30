<?php

declare(strict_types=1);

namespace Modules\Sites\Content;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Modules\Ads\Studio\Designer;
use Modules\Ads\Studio\Render\StudioRenderer;
use Modules\Sites\Models\Site;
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

    public function __construct(private readonly StudioRenderer $renderer, private readonly MediaLibrary $media) {}

    /** Draws and saves a cover for the post; returns false when it could not (the post simply has no cover). */
    public function add(Site $site, SitePost $post, User $by): bool
    {
        if ($post->cover_media !== null && $post->cover_media !== '') {
            return false;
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

    /** The cover as a self-contained page (no scripts, bundled fonts). */
    public static function html(Site $site, SitePost $post): string
    {
        $brand = (array) $site->brand;
        $primary = self::colour((string) ($brand['primary'] ?? ''), '#1d4ed8');
        $accent = self::colour((string) ($brand['accent'] ?? ''), '#0f172a');
        $info = (array) $site->info;
        $area = trim((string) ($info['area'] ?? '')) ?: trim((string) ($info['city'] ?? ''));
        $topic = trim((string) $post->category) !== '' ? (string) $post->category : 'Guide';
        $title = (string) $post->title;
        $size = mb_strlen($title) > 70 ? 76 : (mb_strlen($title) > 45 ? 92 : 108);
        $roofs = '';
        for ($i = 0; $i < 9; $i++) {
            $x = 760 + $i * 110;
            $y = 600 - ($i % 3) * 70;
            $roofs .= '<path d="M'.$x.' '.($y + 300).'V'.($y + 90).'L'.($x + 55).' '.$y.'L'.($x + 110).' '.($y + 90).'V'.($y + 300).'" />';
        }

        return '<!doctype html><html><head><meta charset="utf-8"><style>'.Designer::fontFaces()
            .'*{margin:0;box-sizing:border-box}html,body{width:'.self::WIDTH.'px;height:'.self::HEIGHT.'px;overflow:hidden}'
            .'body{font-family:"Inter Tight",sans-serif;color:#fff;background:linear-gradient(135deg,'.$primary.' 0%,'.$accent.' 100%);position:relative}'
            .'svg{position:absolute;inset:0;opacity:.13}svg path{fill:none;stroke:#fff;stroke-width:6;stroke-linejoin:round}'
            .'.in{position:absolute;inset:96px 110px;display:flex;flex-direction:column;justify-content:space-between}'
            .'.who{font:600 30px/1.2 "Inter Tight";letter-spacing:.01em;opacity:.92}'
            .'.topic{display:inline-block;margin-bottom:28px;padding:10px 22px;border:2px solid rgba(255,255,255,.55);border-radius:999px;font:500 24px/1 "Inter Tight"}'
            .'h1{font:800 '.$size.'px/1.04 "Bricolage Grotesque";letter-spacing:-.02em;max-width:1240px}'
            .'.area{font:500 26px/1 "Inter Tight";opacity:.85}</style></head><body>'
            .'<svg viewBox="0 0 '.self::WIDTH.' '.self::HEIGHT.'" aria-hidden="true">'.$roofs.'</svg>'
            .'<div class="in"><div class="who">'.e($site->displayName()).'</div>'
            .'<div><div class="topic">'.e($topic).'</div><h1>'.e($title).'</h1></div>'
            .'<div class="area">'.e($area !== '' ? $area : $site->displayName()).'</div></div></body></html>';
    }

    private static function colour(string $value, string $fallback): string
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', $value) === 1 ? $value : $fallback;
    }
}
