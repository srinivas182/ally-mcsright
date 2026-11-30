<?php

declare(strict_types=1);

namespace Modules\Marketing\Content;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Models\Tenant;
use stdClass;

/**
 * CT3: how often a writer publishes, chosen by the owner (or HQ for its states). It can only slow the writer down:
 * the earned limit (Cadence: 3 a week, then up to 1 a day) still applies on top.
 *
 * - default: as often as the writer has earned;
 * - alternate: every other day; weekly / twice: on the chosen weekdays; monthly: on a date (1–28) or the last day.
 * - time: when the post goes live on its day, in the brokerage's own time zone (HQ: US Central); none on the default
 *   schedule means as soon as it is approved.
 *
 * The draft is written the night before its day, so a broker who approves by hand has the evening to do it; approved
 * (or automatically published) posts go live at the chosen time.
 */
final class Schedule
{
    public const EVERY = ['default', 'alternate', 'weekly', 'twice', 'monthly'];

    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    public const HQ_ZONE = 'America/Chicago';

    /** @return array{every: string, days: list<string>, date: string, time: string} the desk's schedule, cleaned */
    public static function of(stdClass $desk): array
    {
        $raw = (array) (((array) json_decode((string) ($desk->inputs ?? ''), true))['schedule'] ?? []);

        return self::clean($raw);
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array{every: string, days: list<string>, date: string, time: string}
     */
    public static function clean(array $in): array
    {
        $every = in_array($in['every'] ?? null, self::EVERY, true) ? (string) $in['every'] : 'default';
        $days = array_values(array_intersect(self::DAYS, array_map('strval', (array) ($in['days'] ?? []))));
        $days = match ($every) {
            'weekly' => array_slice($days !== [] ? $days : ['tue'], 0, 1),
            'twice' => count($days) === 2 ? $days : ['tue', 'fri'],
            default => [],
        };
        $date = (string) ($in['date'] ?? '1');
        $date = $date === 'last' || (ctype_digit($date) && (int) $date >= 1 && (int) $date <= 28) ? $date : '1';
        // No time chosen: a post goes live as soon as it is approved (or published automatically).
        $time = preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) ($in['time'] ?? '')) === 1 ? (string) $in['time'] : ($every === 'default' ? '' : '08:00');

        return ['every' => $every, 'days' => $days, 'date' => $every === 'monthly' ? $date : '1', 'time' => $time];
    }

    public static function zone(stdClass $desk): string
    {
        return (int) $desk->tenant_id > 0 ? ((string) (Tenant::query()->whereKey((int) $desk->tenant_id)->value('timezone') ?: 'America/New_York')) : self::HQ_ZONE;
    }

    /**
     * Whether a local date is a publishing day for this schedule.
     *
     * @param  array{every: string, days: list<string>, date: string, time: string}  $s
     */
    public static function isDay(array $s, CarbonImmutable $day, stdClass $desk): bool
    {
        return match ($s['every']) {
            'default' => true,
            'alternate' => self::lastDay($desk) === null || self::lastDay($desk)->diffInDays($day->startOfDay(), false) >= 2,
            'weekly', 'twice' => in_array(strtolower($day->format('D')), $s['days'], true),
            'monthly' => $s['date'] === 'last' ? $day->isLastOfMonth() : $day->day === (int) $s['date'],
            default => true,
        };
    }

    /**
     * Whether the nightly writer should write for this desk now: always on the default schedule (the earned limit
     * decides); otherwise only when tomorrow (local) is a publishing day and nothing has been written for it yet.
     */
    public static function writeTonight(stdClass $desk, ?CarbonImmutable $now = null): bool
    {
        $s = self::of($desk);
        if ($s['every'] === 'default') {
            return true;
        }
        $local = ($now ?? CarbonImmutable::now())->setTimezone(self::zone($desk));
        $day = $local->hour >= 12 ? $local->addDay()->startOfDay() : $local->startOfDay(); // the run is at night or in the small hours
        if (! self::isDay($s, $day, $desk)) {
            return false;
        }

        return ! DB::connection(Connections::control())->table('content_drafts')->where('desk_id', (int) $desk->id)->where('status', '!=', 'skipped')
            ->where('created_at', '>=', $day->subHours(20)->utc())->exists();
    }

    /**
     * When an approved post goes live: on the default and every-other-day schedules, the next time the clock shows
     * the chosen time (within a day); on chosen days, that day's time, or now when it is that day and the time has
     * passed (a late approval is not held back a whole week).
     */
    public static function publishAt(stdClass $desk, ?CarbonImmutable $now = null): CarbonImmutable
    {
        $now ??= CarbonImmutable::now();
        $s = self::of($desk);
        if ($s['time'] === '') {
            return $now;
        }
        $local = $now->setTimezone(self::zone($desk));
        [$h, $m] = array_map('intval', explode(':', $s['time']));
        $today = $local->startOfDay()->setTime($h, $m);
        if (in_array($s['every'], ['default', 'alternate'], true)) {
            return ($today->gt($local) ? $today : $today->addDay())->utc();
        }
        for ($i = 0; $i < 3; $i++) {
            $day = $local->addDays($i)->startOfDay();
            if (self::isDay($s, $day, $desk)) {
                $at = $day->setTime($h, $m);

                return ($at->gt($local) ? $at : $now)->utc();
            }
        }

        return $now;
    }

    /** The local day of this desk's most recent post, for "every other day". */
    private static function lastDay(stdClass $desk): ?CarbonImmutable
    {
        $at = DB::connection(Connections::control())->table('content_drafts')->where('desk_id', (int) $desk->id)->where('status', '!=', 'skipped')->max('created_at');

        return $at !== null ? CarbonImmutable::parse((string) $at, 'UTC')->setTimezone(self::zone($desk))->addDay()->startOfDay() : null;
    }
}
