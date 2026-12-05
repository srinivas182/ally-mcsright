<?php

declare(strict_types=1);

namespace Modules\Marketing\Content;

use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Ads\Social\SocialPost;
use Modules\Ads\Social\SocialPosts;
use Modules\Core\Audit\AuditLogger;
use Modules\Sites\Content\MediaLibrary;
use Modules\Sites\Content\PostCover;
use Modules\Sites\Content\PostCta;
use Modules\Sites\Models\Site;
use Modules\Sites\Models\SiteMedia;
use Modules\Sites\Models\SitePost;
use Throwable;

/**
 * CT4: a newly published post (a brokerage's or RightAlly's own) shared to the Facebook Pages, Instagram and LinkedIn
 * pages chosen for its writer, through the same posting as Ally Studio, so the same rules apply: only places the
 * person may post to, Fair Housing checked, the brokerage named, each network's own link tag, one result per place.
 *
 * Each share carries the post's short description, a link to it, up to five topic hashtags plus the brand's own
 * (#AcmeRealty, #RightAlly), and a square picture in the brand's colours (JPEG, as Instagram requires).
 */
final class BlogShare
{
    public const SIZE = 1080;

    public const MAX_TAGS = 5;

    public function __construct(private readonly SocialPosts $social, private readonly PostCover $covers) {}

    /**
     * Hashtags for a post: where it is, what it is about, and the brand last. Built from rules (no AI, no credits),
     * never about people (fair housing).
     *
     * @return list<string>
     */
    public static function hashtags(string $brand, string $city, string $state, string $intent): array
    {
        $tag = fn (string $words): string => '#'.preg_replace('/[^A-Za-z0-9]/', '', Str::studly(Str::ascii($words)));
        $stateName = Topics::STATES[strtoupper($state)] ?? $state;
        $tags = array_filter([
            $city !== '' ? $tag($city.' homes') : null,
            $city !== '' ? $tag($city.' real estate') : null,
            $stateName !== '' ? $tag($stateName.' real estate') : null,
            ...match ($intent) {
                'buy' => [$tag('home buying'), $tag('first time home buyer')],
                'sell' => [$tag('home selling'), $tag('sell your home')],
                'software' => [$tag('real estate broker'), $tag('real estate agents')],
                default => [$tag('real estate'), $tag('local market')],
            },
        ], fn (?string $t): bool => $t !== null && mb_strlen($t) > 2);
        $tags = array_slice(array_values(array_unique($tags)), 0, self::MAX_TAGS);
        $own = $tag($brand);

        return array_values(array_unique([...$tags, ...(mb_strlen($own) > 2 ? [$own] : [])]));
    }

    /**
     * The words of the share: the short description, then the hashtags. The link is added per network.
     *
     * @param  list<string>  $tags
     */
    public static function text(string $title, string $summary, array $tags): string
    {
        $lead = trim($summary) !== '' ? trim($summary) : $title;

        return mb_substr($title.(mb_stripos($lead, $title) === false ? "\n\n".$lead : ''), 0, 900)."\n\n".implode(' ', $tags);
    }

    /**
     * Shares a brokerage's post to the chosen places. Returns null (and records why) when nothing could be shared.
     *
     * @param  list<string>  $places  place keys from SocialPosts::places()
     * @param  string|null  $text  the words to share (from the approval card); null builds them
     */
    public function shareSitePost(Site $site, SitePost $post, string $url, User $by, array $places, ?string $text = null): ?SocialPost
    {
        $info = (array) $site->info;
        $brand = (array) $site->brand;
        $city = trim((string) ($info['city'] ?? '')) ?: trim((string) ($info['area'] ?? ''));
        $tags = self::hashtags($site->displayName(), $city, (string) ($info['state'] ?? ''), PostCta::intent($post));
        if ($post->cover_media === null || $post->cover_media === '') {
            $this->covers->add($site, $post, $by); // CT5: the cover job may not have run yet
        }
        $image = $this->image(PostCover::card(['name' => $site->displayName(), 'title' => (string) $post->title,
            'topic' => trim((string) $post->category) ?: 'Guide', 'area' => $city ?: $site->displayName(),
            'primary' => (string) ($brand['primary'] ?? ''), 'accent' => (string) ($brand['accent'] ?? '')] + $this->photo($post), self::SIZE, self::SIZE), 'sites/'.(int) $site->tenant_id.'/share');

        // Dec 2026: the wording the broker saw (and maybe changed) on the approval card, when there is one.
        $words = $text !== null && trim($text) !== '' ? mb_substr(trim($text), 0, 2000) : self::text((string) $post->title, (string) ($post->meta_description ?: $post->excerpt), $tags);

        return $this->send($by, $words, $url, $image, $places, (string) $post->title);
    }

    /**
     * Shares one of RightAlly's own posts or pages (HQ's desks), in RightAlly's colours.
     *
     * @param  list<string>  $places
     */
    public function shareHq(string $title, string $summary, string $url, string $state, string $city, User $by, array $places, ?string $photo = null): ?SocialPost
    {
        $tags = self::hashtags('RightAlly', $city, $state, 'software');
        $image = $this->image(PostCover::card(['name' => 'RightAlly', 'title' => $title, 'topic' => 'For brokers and agents',
            'area' => $city !== '' ? $city.', '.$state : (Topics::STATES[$state] ?? $state), 'primary' => '#155DFC', 'accent' => '#04163F']
            + ($photo !== null ? ['photo' => $photo] : []), self::SIZE, self::SIZE), 'marketing/share');

        return $this->send($by, self::text($title, $summary, $tags), $url, $image, $places, $title);
    }

    /** @param  list<string>  $places */
    private function send(User $by, string $text, string $url, ?string $image, array $places, string $title): ?SocialPost
    {
        $chosen = collect($this->social->places($by))->whereIn('key', $places);
        if ($image === null) {
            $chosen = $chosen->reject(fn (array $p): bool => $p['channel'] === 'instagram'); // Instagram cannot post without a picture
        }
        $chosen = $chosen->reject(fn (array $p): bool => in_array($p['channel'], ['google', 'youtube'], true));
        if ($chosen->isEmpty()) {
            app(AuditLogger::class)->record('marketing.share.skipped', metadata: ['title' => $title, 'why' => 'no place this person may post to'], severity: 'notice');

            return null;
        }
        try {
            return $this->social->schedule($by, ['text' => $text, 'link' => $url, 'image_url' => $image, 'places' => $chosen->pluck('key')->all()]);
        } catch (Throwable $e) {
            report($e);
            app(AuditLogger::class)->record('marketing.share.failed', metadata: ['title' => $title, 'why' => mb_substr($e->getMessage(), 0, 200)], severity: 'warning');

            return null;
        }
    }

    /**
     * CT5: the post's cover photo (a stock photo or the brokerage's own upload) for the shared picture; nothing for the
     * cover drawn in the website's colours, which would only repeat the title.
     *
     * @return array{photo?: string}
     */
    private function photo(SitePost $post): array
    {
        $media = $post->cover_media !== null && $post->cover_media !== '' ? SiteMedia::query()->where('ulid', $post->cover_media)->first() : null;
        if ($media === null || ($media->credit === null && str_starts_with($media->alt, 'Cover image: '))) {
            return [];
        }
        $uri = PostCover::dataUri($media->path.'-'.MediaLibrary::SIZES['hero'].'.webp');

        return $uri !== null ? ['photo' => $uri] : [];
    }

    /** Draws and stores the square picture; its https address, or null (no https storage, or it could not be drawn). */
    private function image(string $html, string $folder): ?string
    {
        $jpeg = $this->covers->jpeg($html, self::SIZE, self::SIZE);
        if ($jpeg === null) {
            return null;
        }
        $path = $folder.'/'.Str::ulid().'.jpg';
        Storage::disk(MediaLibrary::disk())->put($path, $jpeg, ['visibility' => 'public', 'CacheControl' => 'public, max-age=31536000, immutable', 'ContentType' => 'image/jpeg']);
        $url = MediaLibrary::publicUrl($path);

        return str_starts_with($url, 'https://') ? $url : null;
    }
}
