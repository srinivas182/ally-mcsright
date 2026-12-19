<?php

declare(strict_types=1);

namespace Modules\Insights;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\Fields;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Support\Connections;
use Modules\Crm\ContactVisibility;
use Modules\Crm\Models\Lead;
use Modules\Transactions\Models\Deal;

/**
 * UX2 (owner's design, Dec 2026): "Your numbers" on the dashboard. Each person picks what to count, whose work, over
 * what time, an optional goal and how to show it. A number is always worked out for the person looking at it, within
 * what they may see: a number an owner shares with everyone shows each agent their own work, never the brokerage's.
 */
final class DashboardNumbers
{
    /** What can be counted: label, unit (count, money, minutes) and whether lower is better. */
    public const MEASURES = [
        'listings_taken' => ['Listings taken', 'count', false],
        'deals_closed' => ['Deals closed', 'count', false],
        'closed_volume' => ['Closed volume', 'money', false],
        'commission' => ['Commission earned', 'money', false],
        'under_contract' => ['Deals put under contract', 'count', false],
        'new_leads' => ['New leads', 'count', false],
        'response_time' => ['Average lead response', 'minutes', true],
        'contacts_added' => ['Contacts added', 'count', false],
        'agents_joined' => ['Agents joined', 'count', false],
    ];

    public const PERIODS = ['today' => 'Today', 'week' => 'This week', 'month' => 'This month', 'quarter' => 'This quarter', 'year' => 'This year'];

    public const WHOSE = ['all', 'me', 'agent'];

    public const SHOW = ['number', 'progress', 'trend'];

    public const SEEN_BY = ['me', 'managers', 'everyone'];

    private const TABLE = 'dashboard_numbers';

    /**
     * The numbers on this person's dashboard: their own, then those others shared with them; a starter set until they
     * add their own.
     *
     * @return list<array<string, mixed>>
     */
    public function for(User $viewer): array
    {
        $rows = $this->rows($viewer);
        if ($rows === []) {
            $rows = array_map(fn (array $r): array => $r + ['id' => null, 'user_id' => $viewer->id, 'agent_id' => null, 'goal' => null, 'seen_by' => 'me'], self::starter($viewer));
        }

        return array_values(array_filter(array_map(fn (array $r): ?array => $this->tile($viewer, $r), $rows)));
    }

    /**
     * One number, worked out for the viewer (also the preview while choosing).
     *
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>|null
     */
    public function tile(User $viewer, array $r): ?array
    {
        $measure = (string) ($r['measure'] ?? '');
        if (! isset(self::MEASURES[$measure]) || ($measure === 'commission' && ! Fields::visible($viewer, 'commission'))) {
            return null;
        }
        [$label, $unit, $lowerIsBetter] = self::MEASURES[$measure];
        $period = isset(self::PERIODS[$r['period'] ?? '']) ? (string) $r['period'] : 'month';
        $people = $this->people($viewer, (string) ($r['whose'] ?? 'all'), isset($r['agent_id']) ? (int) $r['agent_id'] : null);
        [$from, $to] = self::range($period, 0);
        $value = $this->value($viewer, $measure, $people, $from, $to);
        $show = in_array($r['show'] ?? null, self::SHOW, true) ? (string) $r['show'] : 'number';
        $goal = isset($r['goal']) && is_numeric($r['goal']) && (float) $r['goal'] > 0 ? (float) $r['goal'] : null;
        $trend = $show === 'trend' ? array_map(fn (int $back): float => $this->value($viewer, $measure, $people, ...self::range($period, $back)), [5, 4, 3, 2, 1, 0]) : [];

        // QA 19 Dec (Dinakar BUG-049): with no lead answered yet, the response time is "—", not "0 min".
        $empty = $measure === 'response_time' && $value === 0.0 && ! $this->anyAnswered($viewer, $people, $from, $to);

        return ['id' => $r['id'] ?? null, 'measure' => $measure, 'empty' => $empty, 'period' => $period, 'whose' => $r['whose'] ?? 'all', 'show' => $show, 'goal' => $goal,
            'seen_by' => $r['seen_by'] ?? 'me', 'mine' => (int) ($r['user_id'] ?? 0) === $viewer->id,
            'title' => $label.' '.mb_strtolower(self::PERIODS[$period]), 'value' => $value, 'unit' => $unit, 'lower_is_better' => $lowerIsBetter, 'trend' => $trend,
            'foot' => $empty ? 'No lead answered yet '.mb_strtolower(self::PERIODS[$period]).'.' : self::foot($value, $goal, $lowerIsBetter, $unit, $period, $trend)];
    }

    /**
     * @param  array<string, mixed>  $in
     */
    public function save(User $by, ?int $id, array $in): void
    {
        $row = $this->clean($by, $in);
        $db = DB::connection(Connections::cell());
        $now = CarbonImmutable::now();
        if ($id !== null) {
            $db->table(self::TABLE)->where('id', $id)->where('tenant_id', $by->tenant_id)->where('user_id', $by->id)->update($row + ['updated_at' => $now]) || abort(404);
        } else {
            $position = (int) $db->table(self::TABLE)->where('tenant_id', $by->tenant_id)->where('user_id', $by->id)->max('position') + 1;
            $db->table(self::TABLE)->insert($row + ['tenant_id' => $by->tenant_id, 'user_id' => $by->id, 'position' => $position, 'created_at' => $now, 'updated_at' => $now]);
        }
        app(AuditLogger::class)->record('insights.dashboard_number.saved', metadata: ['measure' => $row['measure'], 'seen_by' => $row['seen_by']], severity: 'info');
    }

    /** Takes a number off this person's own dashboard (the work it counts is not touched). */
    public function remove(User $by, int $id): void
    {
        DB::connection(Connections::cell())->table(self::TABLE)->where('id', $id)->where('tenant_id', $by->tenant_id)->where('user_id', $by->id)->delete() || abort(404);
    }

    /**
     * Puts this person's own numbers in the order given.
     *
     * @param  list<int>  $ids
     */
    public function order(User $by, array $ids): void
    {
        $db = DB::connection(Connections::cell());
        foreach ($ids as $n => $id) {
            $db->table(self::TABLE)->where('id', $id)->where('tenant_id', $by->tenant_id)->where('user_id', $by->id)->update(['position' => $n + 1]);
        }
    }

    /**
     * Their own numbers, then numbers others shared with them.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(User $viewer): array
    {
        $manager = in_array($viewer->kind, [UserKind::Owner, UserKind::Staff], true);

        return array_values(DB::connection(Connections::cell())->table(self::TABLE)->where('tenant_id', $viewer->tenant_id)
            ->where(fn ($q) => $q->where('user_id', $viewer->id)->orWhere('seen_by', 'everyone')->when($manager, fn ($q) => $q->orWhere('seen_by', 'managers')))
            ->orderByRaw('user_id = ? desc', [$viewer->id])->orderBy('position')->limit(12)->get()->map(fn ($r): array => (array) $r)->all());
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array{measure: string, period: string, whose: string, agent_id: int|null, goal: float|null, show: string, seen_by: string}
     */
    private function clean(User $by, array $in): array
    {
        $measure = (string) ($in['measure'] ?? '');
        if (! isset(self::MEASURES[$measure]) || ($measure === 'commission' && ! Fields::visible($by, 'commission'))) {
            throw ValidationException::withMessages(['measure' => 'Choose what to count.']);
        }
        $whose = in_array($in['whose'] ?? null, self::WHOSE, true) ? (string) $in['whose'] : 'all';
        $agent = null;
        if ($whose === 'agent') {
            $agent = User::query()->where('ulid', (string) ($in['agent'] ?? ''))->value('id');
            $people = Numbers::people($by);
            if ($agent === null || $people === false || (is_array($people) && ! in_array((int) $agent, $people, true))) {
                throw ValidationException::withMessages(['agent' => 'Choose one of your agents.']);
            }
        }
        $seenBy = in_array($in['seen_by'] ?? null, self::SEEN_BY, true) ? (string) $in['seen_by'] : 'me';
        // Only owners and staff share numbers with others.
        if ($seenBy !== 'me' && ! in_array($by->kind, [UserKind::Owner, UserKind::Staff], true)) {
            $seenBy = 'me';
        }

        return ['measure' => $measure, 'period' => isset(self::PERIODS[$in['period'] ?? '']) ? (string) $in['period'] : 'month', 'whose' => $whose,
            'agent_id' => $agent !== null ? (int) $agent : null, 'goal' => isset($in['goal']) && is_numeric($in['goal']) && (float) $in['goal'] > 0 ? round((float) $in['goal'], 2) : null,
            'show' => in_array($in['show'] ?? null, self::SHOW, true) ? (string) $in['show'] : 'number', 'seen_by' => $seenBy];
    }

    /**
     * Whose work a number counts, never wider than what the viewer may see: null = the whole brokerage.
     *
     * @return list<int>|null
     */
    private function people(User $viewer, string $whose, ?int $agent): ?array
    {
        $scope = Numbers::people($viewer);
        if ($whose === 'me' || $scope === false) {
            return [$viewer->id];
        }
        if ($whose === 'agent' && $agent !== null && ($scope === null || in_array($agent, $scope, true))) {
            return [$agent];
        }

        return $scope;
    }

    /** @param  list<int>|null  $people */
    private function anyAnswered(User $viewer, ?array $people, CarbonImmutable $from, CarbonImmutable $to): bool
    {
        return Lead::query()->when($people !== null, fn (Builder $q) => $q->whereIn('assigned_user_id', (array) $people))->whereBetween('created_at', [$from, $to])
            ->whereNotNull('response_seconds')->exists();
    }

    /**
     * @param  list<int>|null  $people
     */
    private function value(User $viewer, string $measure, ?array $people, CarbonImmutable $from, CarbonImmutable $to): float
    {
        $deals = fn (): Builder => Deal::query()->when($people !== null, fn (Builder $q) => $q->whereIn('agent_user_id', (array) $people));
        $closed = fn (): Builder => $deals()->where('status', 'closed')->whereBetween('closed_on', [$from->toDateString(), $to->toDateString()]);
        $leads = fn (): Builder => Lead::query()->when($people !== null, fn (Builder $q) => $q->whereIn('assigned_user_id', (array) $people))->whereBetween('created_at', [$from, $to]);

        return (float) match ($measure) {
            'listings_taken' => $deals()->whereIn('type', ['listing', 'dual'])->whereBetween('created_at', [$from, $to])->count(),
            'deals_closed' => $closed()->count(),
            'closed_volume' => $closed()->sum('price_cents') / 100,
            'commission' => $closed()->sum('gci_cents') / 100,
            'under_contract' => $deals()->whereNotNull('contract_date')->whereBetween('contract_date', [$from->toDateString(), $to->toDateString()])->count(),
            'new_leads' => $leads()->count(),
            'response_time' => round(((float) $leads()->whereNotNull('response_seconds')->avg('response_seconds')) / 60, 1),
            'contacts_added' => app(ContactVisibility::class)->query($viewer)->whereNull('merged_into_id')
                ->when($people !== null, fn (Builder $q) => $q->whereIn('owner_user_id', (array) $people))->whereBetween('created_at', [$from, $to])->count(),
            'agents_joined' => User::query()->where('kind', UserKind::Agent)->when($people !== null, fn (Builder $q) => $q->whereIn('id', (array) $people))
                ->whereBetween('created_at', [$from, $to])->count(),
            default => 0,
        };
    }

    /**
     * The start and end of a period, $back periods ago.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private static function range(string $period, int $back): array
    {
        $now = CarbonImmutable::now();
        $start = match ($period) {
            'today' => $now->subDays($back)->startOfDay(),
            'week' => $now->subWeeks($back)->startOfWeek(),
            'quarter' => $now->subQuarters($back)->startOfQuarter(),
            'year' => $now->subYears($back)->startOfYear(),
            default => $now->subMonthsNoOverflow($back)->startOfMonth(),
        };
        $end = match ($period) {
            'today' => $start->endOfDay(),
            'week' => $start->endOfWeek(),
            'quarter' => $start->endOfQuarter(),
            'year' => $start->endOfYear(),
            default => $start->endOfMonth(),
        };

        return [$start, $end];
    }

    /**
     * One plain line under a number: how far from the goal, or how it compares with the period before.
     *
     * @param  list<float>  $trend
     */
    private static function foot(float $value, ?float $goal, bool $lowerIsBetter, string $unit, string $period, array $trend): string
    {
        $fmt = fn (float $v): string => match ($unit) {
            'money' => '$'.number_format($v),
            'minutes' => rtrim(rtrim(number_format($v, 1), '0'), '.').' min',
            default => number_format($v),
        };
        if ($goal !== null) {
            if ($lowerIsBetter) {
                return $value <= $goal ? 'Within your goal of '.$fmt($goal) : $fmt($value - $goal).' over your goal';
            }

            return $value >= $goal ? 'Goal reached' : $fmt($goal - $value).' to go';
        }
        if (count($trend) >= 2 && $trend[4] > 0) {
            $change = (int) round(($trend[5] - $trend[4]) / $trend[4] * 100);

            return ($change >= 0 ? 'Up ' : 'Down ').abs($change).'% on the '.($period === 'year' ? 'year' : $period).' before';
        }

        return self::PERIODS[$period];
    }

    /**
     * What a dashboard shows before its person adds their own numbers.
     *
     * @return list<array{measure: string, period: string, whose: string, show: string}>
     */
    private static function starter(User $viewer): array
    {
        $manager = in_array($viewer->kind, [UserKind::Owner, UserKind::Staff], true);

        return $manager
            ? [['measure' => 'deals_closed', 'period' => 'month', 'whose' => 'all', 'show' => 'number'], ['measure' => 'closed_volume', 'period' => 'year', 'whose' => 'all', 'show' => 'trend'],
                ['measure' => 'response_time', 'period' => 'month', 'whose' => 'all', 'show' => 'number'], ['measure' => 'agents_joined', 'period' => 'quarter', 'whose' => 'all', 'show' => 'number']]
            : [['measure' => 'deals_closed', 'period' => 'month', 'whose' => 'me', 'show' => 'number'], ['measure' => 'closed_volume', 'period' => 'year', 'whose' => 'me', 'show' => 'trend'],
                ['measure' => 'new_leads', 'period' => 'month', 'whose' => 'me', 'show' => 'number'], ['measure' => 'response_time', 'period' => 'month', 'whose' => 'me', 'show' => 'number']];
    }
}
