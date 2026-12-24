<?php

declare(strict_types=1);

namespace Modules\Team\Profile;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Ads\Studio\BrandKits;
use Modules\Ads\Studio\StudioHeadshots;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Support\Phone;
use Modules\Sites\AgentSites;
use Modules\Sites\Ai\ContentStudio;
use Modules\Sites\Content\MediaLibrary;
use Modules\Sites\Content\SocialLinks;
use Modules\Sites\Models\Site;
use Throwable;

/**
 * Broker feedback (Dec 2026): "how quickly can a new broker or agent get to a 100% profile?" One short page, in under five
 * minutes: a photo (uploaded or taken with the camera; the background is cleaned where the photo tool is set up), title,
 * phone, a bio written by AI from three spoken or typed answers, areas, Instagram and a meeting link. Everything goes into
 * the person's brand kit, which feeds their designs, email signature and (for agents) their website.
 */
final class ProfileFinish
{
    /** What a complete profile has, in the order the page asks for it. */
    public const ITEMS = ['photo' => 'Your photo', 'title' => 'Your title', 'phone' => 'Your phone', 'bio' => 'A short bio', 'areas' => 'The areas you serve',
        'instagram' => 'Your Instagram', 'booking_url' => 'A meeting link'];

    public function __construct(private readonly BrandKits $kits) {}

    public static function for(User $user): bool
    {
        return $user->isKind(UserKind::Owner) || $user->isKind(UserKind::Agent);
    }

    /** Items that are nice to have, not needed for 100%. */
    private const OPTIONAL = ['booking_url'];

    /**
     * @return array{percent: int, items: list<array{key: string, label: string, done: bool, optional: bool}>, kit: array<string, mixed>, shown: array<string, string>}
     */
    public function status(User $user): array
    {
        $kit = $this->kits->forUser($user);
        $d = $kit['details'];
        // QA 18 Dec (Lakshmi B087): what an agent filled in on My website counts too (it stayed at 14%).
        $site = $user->isKind(UserKind::Agent) ? rescue(fn () => app(AgentSites::class)->forUser($user), null, false) : null;
        $info = $site !== null ? (array) ($site->info ?? []) : [];
        $fromSite = ['photo' => $info['photo'] ?? null, 'title' => $info['tagline'] ?? null, 'phone' => $info['phone'] ?? null, 'bio' => $info['bio'] ?? null,
            'areas' => $info['areas'] ?? null, 'instagram' => ((array) ($info['social'] ?? []))['instagram'] ?? null];
        $items = [];
        foreach (self::ITEMS as $k => $label) {
            $own = $k === 'photo' ? $kit['headshot'] !== null : trim((string) ($d[$k] ?? '')) !== '';
            $items[] = ['key' => $k, 'label' => $label, 'done' => $own || trim((string) ($fromSite[$k] ?? '')) !== '',
                'optional' => in_array($k, self::OPTIONAL, true)];
        }
        // QA 17 Dec (Lakshmi B065): optional items (the meeting link) never hold the profile below 100%.
        $needed = 0;
        $done = 0;
        foreach ($items as $i) {
            if (! $i['optional']) {
                $needed++;
                $done += $i['done'] ? 1 : 0;
            }
        }

        // QA 19 Dec (Lakshmi B104): the form shows what is saved, from the brand kit or else from My website, so saving
        // it never empties a box the person had filled in elsewhere.
        $shown = [];
        foreach (['title', 'phone', 'bio', 'areas', 'instagram', 'booking_url'] as $k) {
            $own = trim((string) ($d[$k] ?? ''));
            $shown[$k] = $own !== '' ? $own : trim((string) ($fromSite[$k] ?? ''));
        }

        return ['percent' => (int) round($done * 100 / max(1, $needed)), 'items' => $items, 'kit' => $kit, 'shown' => $shown];
    }

    /** The percent, cached for the banner (cleared on every save). */
    public function percent(User $user): int
    {
        return (int) Cache::remember(self::key($user), 600, fn (): int => $this->status($user)['percent']);
    }

    /**
     * Saves part of the profile: only the keys given change; the rest of the brand kit stays as it was.
     *
     * @param  array<string, string>  $details
     */
    public function save(User $user, array $details, ?UploadedFile $photo = null): void
    {
        $kit = $this->kits->forUser($user);
        $merged = array_merge(array_filter($kit['details'], fn ($v): bool => $v !== ''), array_map(fn ($v): string => trim((string) $v), $details));
        $this->kits->save($user, $user, ['details' => $merged, 'languages' => $kit['languages'], 'collection' => $kit['collection'], 'colors' => $kit['colors'], 'fonts' => $kit['fonts']],
            $photo !== null ? ['headshot' => $photo] : []);
        // Owner's request (Dec 2026): studio versions of a new photo for the person to pick from.
        if ($photo !== null) {
            rescue(fn () => app(StudioHeadshots::class)->make($user), null, true);
            rescue(fn () => $this->syncWebsitePhoto($user), null, true);
        }
        // An agent's website shows the same bio, areas and phone.
        $site = $user->isKind(UserKind::Agent) ? app(AgentSites::class)->forUser($user) : null;
        if ($site !== null) {
            $info = (array) $site->info;
            foreach (['bio' => 'bio', 'areas' => 'areas', 'phone' => 'phone', 'tagline' => 'tagline'] as $from => $to) {
                if (array_key_exists($from, $details)) {
                    $info[$to] = (string) $merged[$from];
                }
            }
            // QA 21 Dec (Lakshmi B106): the Instagram given here shows on the website and the card too.
            if (array_key_exists('instagram', $details)) {
                $info['social'] = SocialLinks::clean(['instagram' => (string) $merged['instagram']] + (array) ($info['social'] ?? []));
            }
            $site->info = $info;
            $site->save();
        }
        // Story 2: the phone given here is the agent's own, so it also becomes their mobile for lead alerts when none is set.
        $digits = array_key_exists('phone', $details) ? Phone::digits((string) $details['phone']) : null;
        if ($digits !== null && trim((string) ($user->phone ?? '')) === '') {
            $user->forceFill(['phone' => '+1'.$digits])->save();
        }
        Cache::forget(self::key($user));
    }

    /**
     * A bio from three short answers. Written by AI where the person can use the website writer; otherwise put together
     * from their own words. Never saved until they keep it.
     *
     * @param  array{years?: string, areas?: string, different?: string}  $answers
     */
    public function writeBio(User $user, array $answers): string
    {
        $years = trim(mb_substr((string) ($answers['years'] ?? ''), 0, 200));
        $areas = trim(mb_substr((string) ($answers['areas'] ?? ''), 0, 300));
        $different = trim(mb_substr((string) ($answers['different'] ?? ''), 0, 800));
        if ($years.$areas.$different === '') {
            throw ValidationException::withMessages(['answers' => 'Answer at least one question, by typing or with the mic.']);
        }
        $name = $this->kits->forUser($user)['details']['display_name'] ?? $user->name;
        // QA 15 Dec (Lakshmi F3): a broker owner's bio says so, not "a real estate agent".
        $role = trim((string) ($this->kits->forUser($user)['details']['title'] ?? '')) ?: ($user->isKind(UserKind::Owner) ? 'Broker and owner' : 'Real estate agent');
        $site = $user->isKind(UserKind::Owner) ? Site::query()->where('kind', 'brokerage')->first() : app(AgentSites::class)->forUser($user);
        if ($site !== null) {
            try {
                $bio = (string) app(ContentStudio::class)->assist($site, 'bio', ['profile' => ['name' => $name, 'role' => $role, 'areas' => $areas, 'years' => $years, 'specialties' => $different]], $user)['result'];
                if (trim($bio) !== '') {
                    return mb_substr(trim($bio), 0, 1500);
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
        $first = (string) strtok((string) $name, ' ');

        return trim(implode(' ', array_filter([
            $areas !== '' ? "{$name} helps buyers and sellers in {$areas}." : "{$name} helps buyers and sellers find the right home.",
            $years !== '' ? "{$first} has been in real estate {$years}." : null,
            $different !== '' ? rtrim($different, '.').'.' : null,
            "Call or message {$first} any time to talk about your plans.",
        ])));
    }

    /**
     * Story 1: a new agent website starts from the finished profile. Fills only the empty boxes (title as the tagline,
     * phone, areas, bio and Instagram) and uses the profile photo, so an agent never types the same things twice.
     */
    public function fillNewWebsite(User $user): void
    {
        $site = $user->isKind(UserKind::Agent) ? app(AgentSites::class)->forUser($user) : null;
        if ($site === null) {
            return;
        }
        $d = $this->kits->forUser($user)['details'];
        $info = (array) $site->info;
        foreach (['title' => 'tagline', 'phone' => 'phone', 'areas' => 'areas', 'bio' => 'bio'] as $from => $to) {
            $value = trim((string) ($d[$from] ?? ''));
            if ($value !== '' && trim((string) ($info[$to] ?? '')) === '') {
                $info[$to] = $value;
            }
        }
        if (trim((string) ($d['instagram'] ?? '')) !== '') {
            $info['social'] = SocialLinks::clean((array) ($info['social'] ?? []) + ['instagram' => (string) $d['instagram']]);
        }
        $site->info = $info;
        $site->save();
        if (empty($info['photo'])) {
            $this->syncWebsitePhoto($user);
        }
        Cache::forget(self::key($user));
    }

    /** Dec 2026: an agent's website uses the photo they picked too. */
    public function syncWebsitePhoto(User $user): void
    {
        $site = $user->isKind(UserKind::Agent) ? app(AgentSites::class)->forUser($user) : null;
        $path = app(BrandKits::class)->paths($user)['headshot'];
        if ($site === null || $path === null || ! Storage::disk('public')->exists($path)) {
            return;
        }
        $tmp = (string) tempnam(sys_get_temp_dir(), 'hs');
        file_put_contents($tmp, (string) Storage::disk('public')->get($path));
        try {
            $media = app(MediaLibrary::class)->store($site, new UploadedFile($tmp, basename($path), null, null, true), (string) $user->name, $user);
            $info = (array) $site->info;
            $info['photo'] = $media->ulid;
            $site->info = $info;
            $site->save();
        } finally {
            @unlink($tmp);
        }
    }

    private static function key(User $user): string
    {
        return 'profile-finish:'.$user->tenant_id.':'.$user->id;
    }
}
