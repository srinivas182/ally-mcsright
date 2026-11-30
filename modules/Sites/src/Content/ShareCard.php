<?php

declare(strict_types=1);

namespace Modules\Sites\Content;

use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * OG1: the picture shown when a page is shared (Facebook, LinkedIn, WhatsApp, Slack, iMessage…) for every page that
 * has no picture of its own: the page's title on a card in the website's own colours, with its name. Used by
 * RightAlly's website, every brokerage website and every agent's pages.
 *
 * The card's address carries the title and a signature, so only titles our own pages asked for are drawn (nobody can
 * make a card with other words under a brokerage's address). Each card is drawn once (1200 × 630, the size every
 * network uses) and kept, so later shares are served at once.
 */
final class ShareCard
{
    public const WIDTH = 1200;

    public const HEIGHT = 630;

    /** The card's address for a page: $root is the website's address, $scope its tenant (0 for RightAlly). */
    public static function url(string $root, int $scope, string $title): string
    {
        $title = self::clean($title);

        return rtrim($root, '/').'/og.jpg?'.http_build_query(['t' => $title, 's' => self::sign($scope, $title)]);
    }

    public static function valid(int $scope, string $title, string $signature): bool
    {
        return hash_equals(self::sign($scope, self::clean($title)), $signature);
    }

    /** The page title without the website's name after it ("Buying in Austin | Acme Realty" → "Buying in Austin"). */
    public static function clean(string $title): string
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));
        $first = trim(explode(' | ', $title)[0]);

        return mb_substr($first !== '' ? $first : $title, 0, 120);
    }

    /**
     * The card as a JPEG, drawn once and kept; null when it cannot be drawn.
     *
     * @param  array{name: string, title: string, topic: string, area: string, primary: string, accent: string}  $card
     */
    public static function jpeg(array $card, int $scope): ?string
    {
        $path = 'og/'.$scope.'/'.sha1((string) json_encode($card)).'.jpg';
        $disk = Storage::disk(MediaLibrary::disk());
        try {
            if ($disk->exists($path)) {
                return (string) $disk->get($path);
            }
            $jpeg = app(PostCover::class)->jpeg(PostCover::card($card, self::WIDTH, self::HEIGHT), self::WIDTH, self::HEIGHT);
            if ($jpeg !== null) {
                $disk->put($path, $jpeg, ['visibility' => 'public', 'CacheControl' => 'public, max-age=31536000, immutable', 'ContentType' => 'image/jpeg']);
            }

            return $jpeg;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private static function sign(int $scope, string $title): string
    {
        return substr(hash_hmac('sha256', $scope.'|'.$title, (string) config('app.key')), 0, 20);
    }
}
