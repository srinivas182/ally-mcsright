<?php

declare(strict_types=1);

namespace Modules\Insights;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Crm\Models\Activity;
use Modules\Crm\Models\Lead;
use Modules\Crm\Models\Task;

/**
 * Dec 2026: the last 7 days in four numbers an agent can act on (on their Today page), and the same for each agent on
 * the broker's Dashboard: how fast new leads got a first reply, calls made, tasks done, and people talked to against
 * the goal planner's weekly number.
 */
final class WeekNumbers
{
    /** @return array{reply_minutes: int|null, leads: int, calls: int, tasks_done: int, contacted: int, goal: int|null} */
    public function for(User $agent, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();

        // QA 16 Dec (Lakshmi B027): a new lead shows in the week's numbers within a minute (it was kept up to 15).
        $latest = (int) Lead::query()->where('assigned_user_id', $agent->id)->max('id');

        return Cache::remember('week-numbers:'.$agent->tenant_id.':'.$agent->id.':'.$now->format('YmdH').':'.$latest, 900, function () use ($agent, $now): array {
            $from = $now->subDays(7);
            $replies = Lead::query()->where('assigned_user_id', $agent->id)->where('created_at', '>=', $from)->whereNotNull('response_seconds')
                ->pluck('response_seconds')->map(fn ($s): int => (int) $s)->sort()->values();
            $daily = app(Planner::class)->daily($agent, $now);

            return [
                'reply_minutes' => $replies->isEmpty() ? null : (int) round($replies[intdiv($replies->count(), 2)] / 60),
                'leads' => Lead::query()->where('assigned_user_id', $agent->id)->where('created_at', '>=', $from)->count(),
                'calls' => Activity::query()->where('user_id', $agent->id)->where('type', 'call')->where('occurred_at', '>=', $from)->count(),
                'tasks_done' => Task::query()->where('assigned_to', $agent->id)->where('completed_at', '>=', $from)->count(),
                'contacted' => Activity::query()->where('user_id', $agent->id)->where('occurred_at', '>=', $from)
                    ->where(fn ($q) => $q->whereIn('type', ['call', 'meeting'])->orWhere(fn ($m) => $m->whereIn('type', ['text', 'email'])->where('direction', 'outbound')))
                    ->distinct()->count('contact_id'),
                'goal' => $daily !== null ? $daily['per_day'] * 5 : null,
            ];
        });
    }

    /**
     * Each active agent's week, most people talked to first.
     *
     * @return list<array{name: string, reply_minutes: int|null, leads: int, calls: int, tasks_done: int, contacted: int, goal: int|null}>
     */
    public function team(): array
    {
        $rows = User::query()->where('kind', UserKind::Agent)->where('status', UserStatus::Active)->orderBy('first_name')->limit(200)->get()
            ->map(fn (User $u): array => ['name' => $u->name] + $this->for($u))->sortByDesc('contacted')->values()->all();

        return array_values($rows);
    }
}
