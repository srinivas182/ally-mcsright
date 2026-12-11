<?php

declare(strict_types=1);

namespace Modules\Team\Profile;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Modules\Ads\Studio\BrandKits;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Sites\AgentSites;
use Modules\Sites\Ai\ContentStudio;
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

    /**
     * @return array{percent: int, items: list<array{key: string, label: string, done: bool}>, kit: array<string, mixed>}
     */
    public function status(User $user): array
    {
        $kit = $this->kits->forUser($user);
        $d = $kit['details'];
        $items = [];
        foreach (self::ITEMS as $k => $label) {
            $items[] = ['key' => $k, 'label' => $label, 'done' => $k === 'photo' ? $kit['headshot'] !== null : trim((string) ($d[$k] ?? '')) !== ''];
        }
        $n = count(array_filter($items, fn (array $i): bool => $i['done']));

        return ['percent' => (int) round($n * 100 / count($items)), 'items' => $items, 'kit' => $kit];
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
        // An agent's website shows the same bio, areas and phone.
        $site = $user->isKind(UserKind::Agent) ? app(AgentSites::class)->forUser($user) : null;
        if ($site !== null) {
            $info = (array) $site->info;
            foreach (['bio' => 'bio', 'areas' => 'areas', 'phone' => 'phone', 'tagline' => 'tagline'] as $from => $to) {
                if (array_key_exists($from, $details)) {
                    $info[$to] = (string) $merged[$from];
                }
            }
            $site->info = $info;
            $site->save();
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
        $site = $user->isKind(UserKind::Owner) ? Site::query()->where('kind', 'brokerage')->first() : app(AgentSites::class)->forUser($user);
        if ($site !== null) {
            try {
                $bio = (string) app(ContentStudio::class)->assist($site, 'bio', ['profile' => ['name' => $name, 'areas' => $areas, 'years' => $years, 'specialties' => $different]], $user)['result'];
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

    private static function key(User $user): string
    {
        return 'profile-finish:'.$user->tenant_id.':'.$user->id;
    }
}
