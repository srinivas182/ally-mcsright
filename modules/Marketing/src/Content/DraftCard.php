<?php

declare(strict_types=1);

namespace Modules\Marketing\Content;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Ads\Social\SocialPosts;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\TenantContext;
use Modules\Sites\Content\MediaLibrary;
use Modules\Sites\Content\PostCover;
use Modules\Sites\Models\Site;
use Modules\Sites\Models\SiteMedia;
use Modules\Sites\SiteSetup;
use stdClass;

/**
 * One approval card for an AI blog writer draft (owner's request, Dec 2026): everything that will go out, seen and
 * changed before approving — the title and text, the photo (a stock photo picked while the draft waits, another one,
 * or one of the website's own), and the social media wording for the pages it will be shared to.
 *
 * Only this brokerage's drafts; the photo always comes from this brokerage's own website media.
 */
final class DraftCard
{
    public function __construct(private readonly PostCover $covers, private readonly MediaLibrary $media, private readonly TenantContext $tenants) {}

    /** Picks a stock photo for a draft that has none (or, with $another, a different one). True when one was set. */
    public function pickPhoto(string $ulid, ?User $by = null, bool $another = false): bool
    {
        $d = $this->draft($ulid);
        $site = app(SiteSetup::class)->brokerageSite();
        if ($d === null || $site === null || $d->kind !== 'post' || (! $another && $d->cover !== null)) {
            return false;
        }
        $by ??= self::someone($d);
        if ($by === null) {
            return false;
        }
        $photo = $this->covers->stockPhoto($site, (string) $d->title, 'Local guides', $by);
        if ($photo === null) {
            return false;
        }
        $this->rows()->where('id', $d->id)->update(['cover' => $photo->ulid, 'updated_at' => now()]);

        return true;
    }

    /** The broker chooses one of the website's own photos for the draft. */
    public function choosePhoto(string $ulid, string $media): void
    {
        $d = $this->draft($ulid) ?? throw ValidationException::withMessages(['draft' => 'This draft has already been answered.']);
        $site = app(SiteSetup::class)->brokerageSite();
        $ok = $site !== null && SiteMedia::query()->where('site_id', $site->id)->where('ulid', $media)->exists();
        if (! $ok) {
            throw ValidationException::withMessages(['cover' => 'Choose a photo from your website\'s photos.']);
        }
        $this->rows()->where('id', $d->id)->update(['cover' => $media, 'updated_at' => now()]);
    }

    /**
     * The social media wording for a draft: the broker's own, or the one sharing would use (title, short description,
     * hashtags for the place and the brokerage).
     */
    public static function shareText(stdClass $d, ?Site $site, string $state): string
    {
        if (is_string($d->share_text ?? null) && trim($d->share_text) !== '') {
            return (string) $d->share_text;
        }
        $tags = BlogShare::hashtags($site?->displayName() ?? '', (string) $d->city, $state, 'default');

        return BlogShare::text((string) $d->title, (string) $d->description, $tags);
    }

    /**
     * Where an approved draft will be shared ("Facebook: Acme Realty"), from the desk's chosen pages.
     *
     * @return list<string>
     */
    public static function shareTo(?stdClass $desk, User $viewer): array
    {
        $keys = (array) (((array) json_decode((string) ($desk->inputs ?? '{}'), true))['share'] ?? []);
        if ($keys === []) {
            return [];
        }

        $out = [];
        foreach (app(SocialPosts::class)->places($viewer) as $p) {
            if (in_array($p['key'], $keys, true)) {
                $out[] = (SocialPosts::CHANNELS[$p['channel']] ?? $p['channel']).': '.$p['name'];
            }
        }

        return $out;
    }

    /** The photo's address for the card, or null. */
    public function photoUrl(stdClass $d): ?string
    {
        return is_string($d->cover ?? null) && $d->cover !== '' ? $this->media->url($d->cover, 'card') : null;
    }

    private function draft(string $ulid): ?stdClass
    {
        return $this->rows()->where('ulid', $ulid)->where('status', 'review')->where('tenant_id', (int) $this->tenants->id())->first();
    }

    private function rows(): Builder
    {
        return DB::connection(Connections::control())->table('content_drafts');
    }

    /** Who the stock photo is saved as, for a draft picked on the queue: the desk's agent, else the owner. */
    private static function someone(stdClass $d): ?User
    {
        $desk = DB::connection(Connections::control())->table('content_desks')->where('id', $d->desk_id)->first();
        $agent = $desk?->user_id !== null ? User::query()->where('status', UserStatus::Active)->find((int) $desk->user_id) : null;

        return $agent ?? User::query()->where('kind', UserKind::Owner)->where('status', UserStatus::Active)->orderBy('id')->first();
    }
}
