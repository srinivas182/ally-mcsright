<?php

declare(strict_types=1);

namespace Modules\Sites\Brief;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Modules\Core\Agents\AgentCredentials;
use Modules\Core\Brief\DailyBriefs;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Sites\Agents\PageScore;
use Modules\Sites\Models\Site;
use Modules\Sites\Reviews\Reviews;

/**
 * Dec 2026: after the 5-minute profile, the next thing that would bring the agent more enquiries from their page, at
 * most two at a time on Today ("good to know"): turn the page on, add the MLS ID so their homes show, a fuller bio,
 * show their reviews, share the page when nobody saw it this week.
 */
final class PageTipsBriefItems
{
    public static function register(DailyBriefs $briefs): void
    {
        $briefs->add('page', self::items(...));
    }

    /** @return list<array<string, mixed>> */
    public static function items(User $user): array
    {
        if (! $user->isKind(UserKind::Agent) && ! $user->isKind(UserKind::Owner)) {
            return [];
        }

        // QA 16 Dec (Lakshmi F8): the page's status and last change are in the key, so "Turn on your own page" goes the
        // moment the page is live instead of staying up to an hour.
        $site = Site::query()->where('kind', 'agent')->where('user_id', $user->id)->first(['status', 'updated_at']);
        $state = $site === null ? 'none' : $site->status.($site->updated_at?->getTimestamp() ?? 0);

        return Cache::remember('page-tips:'.$user->tenant_id.':'.$user->id.':'.$state.':'.now()->format('YmdH'), 3600, fn (): array => array_slice(self::tips($user), 0, 2));
    }

    /** @return list<array<string, mixed>> */
    private static function tips(User $user): array
    {
        $tip = fn (string $key, string $title, string $why, string $action, string $url): array => ['key' => 'page:'.$key, 'title' => $title, 'why' => $why,
            'action' => $action, 'url' => $url, 'urgency' => 1, 'stakes_cents' => null];
        $site = Site::query()->where('kind', 'agent')->where('user_id', $user->id)->first();
        if ($user->isKind(UserKind::Agent) && ($site === null || $site->status !== 'live')) {
            return [$tip('live', 'Turn on your own page', 'Buyers and sellers who find you online reach you directly, and every enquiry comes to you.', 'Set up my page', '/settings/my-website')];
        }
        $tips = [];
        if ($user->isKind(UserKind::Agent) && app(AgentCredentials::class)->mlsIds($user->id) === []) {
            $tips[] = $tip('mls', 'Add your MLS ID so your homes show on your page', 'Your listings and sales then appear on your page by themselves.', 'Add my MLS ID', '/roster/me'); // QA 18 Dec (Lakshmi B072): where the agent sends it
        }
        $bio = $site !== null ? trim((string) ($site->info['bio'] ?? '')) : '';
        if ($site !== null && mb_strlen($bio) < 200) {
            $tips[] = $tip('bio', 'Make your bio a little longer', 'Pages with a few sentences about you get more enquiries. RightAlly can write it from your answers.', 'Improve my bio', '/profile/finish');
        }
        if (app(Reviews::class)->shown($user->id, 1)['count'] === 0) {
            $tips[] = $tip('reviews', 'Show your reviews on your page', 'Connect your Google or RealSatisfied reviews; stars are what people look at first.', 'Show my reviews', '/reviews');
        }
        $score = $site !== null ? app(PageScore::class)->for($user) : null;
        if ($score !== null && $score['views'] === 0) {
            $tips[] = $tip('share', 'Nobody saw your page this week', 'Text it to a few past clients, or put it in your Instagram bio. It takes a minute.', 'Share my page', '/agent');
        }

        return $tips;
    }
}
