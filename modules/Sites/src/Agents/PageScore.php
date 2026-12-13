<?php

declare(strict_types=1);

namespace Modules\Sites\Agents;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Modules\Crm\Models\Lead;
use Modules\Crm\Models\LeadSource;
use Modules\Sites\AgentSites;
use Modules\Sites\Models\Site;
use Modules\Sites\Models\SiteEvent;
use Modules\Sites\SiteSetup;

/**
 * Dec 2026: proof the agent's page works, on their Today page: how many people looked at it and how many got in touch
 * this week (and last week), with one-tap ways to share it. Views count visitors who allowed tracking, so they are a
 * floor, never inflated.
 */
final class PageScore
{
    /** @return array{url: string, card: string, share: string, qr: bool, views: int, views_before: int, enquiries: int}|null */
    public function for(User $user): ?array
    {
        $site = Site::query()->where('kind', 'agent')->where('user_id', $user->id)->where('status', 'live')->first();
        $host = $site !== null ? app(SiteSetup::class)->liveHost() : null;
        if ($site === null || $host === null) {
            return null;
        }
        $path = '/agents/'.$site->slug;
        $referrals = AgentSites::rules()['referrals'];
        $counts = Cache::remember('page-score:'.$site->id.':'.CarbonImmutable::now()->format('YmdH'), 3600, function () use ($path, $user): array {
            $now = CarbonImmutable::now();
            $views = fn (CarbonImmutable $from, CarbonImmutable $to): int => (int) SiteEvent::query()->where('type', 'page')->whereBetween('created_at', [$from, $to])
                ->where(fn ($q) => $q->where('path', $path)->orWhere('path', 'like', $path.'/%'))->distinct()->count('visitor_id');

            return ['views' => $views($now->subDays(7), $now), 'views_before' => $views($now->subDays(14), $now->subDays(7)),
                // Enquiries from their page: to them (their website's forms), or about them.
                'enquiries' => Lead::query()->where('created_at', '>=', $now->subDays(7))->where(fn ($q) => $q->where('landing_url', 'like', '%'.$path.'%')
                    ->orWhere(fn ($w) => $w->where('assigned_user_id', $user->id)->whereIn('source_id', LeadSource::query()->whereIn('name', ['Agent website', 'Refer a friend', 'Business card'])->select('id'))))->count()];
        });

        return ['url' => 'https://'.$host.$path, 'card' => 'https://'.$host.$path.'/card', 'share' => $referrals ? 'https://'.$host.'/r/'.$site->slug : 'https://'.$host.$path, 'qr' => $referrals] + $counts;
    }
}
