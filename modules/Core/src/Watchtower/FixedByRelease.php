<?php

declare(strict_types=1);

namespace Modules\Core\Watchtower;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Support\Connections;
use Throwable;

/**
 * Owner's request (Dec 2026): nobody has to mark problems fixed by hand. When a new release has been running for a day
 * and an open problem has not happened since it started, the release fixed it: the problem is marked "Fixed in" that
 * release. If it happens again it reopens as "Came back" and HQ is emailed, as with any problem marked fixed.
 */
final class FixedByRelease
{
    public const QUIET_HOURS = 24;

    /** Notes when the running release started (the first check after a deploy). */
    public static function noteRelease(): void
    {
        $release = Release::current();
        if ($release === 'dev' || ! Schema::connection(Connections::control())->hasColumn('watchtower_settings', 'release')) {
            return;
        }
        $t = Settings::db()->table('watchtower_settings');
        $row = $t->clone()->first(['release']);
        if ($row === null) {
            $t->clone()->insert(['release' => $release, 'release_started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        } elseif ($row->release !== $release) {
            $t->clone()->update(['release' => $release, 'release_started_at' => now()]);
        }
    }

    /** Marks quiet problems fixed by the running release once it has run for a day. Returns how many. */
    public static function sweep(): int
    {
        try {
            $row = Settings::db()->table('watchtower_settings')->first(['release', 'release_started_at']);
        } catch (Throwable) {
            return 0;
        }
        if ($row === null || $row->release === null || $row->release !== Release::current() || $row->release_started_at === null) {
            return 0;
        }
        $started = CarbonImmutable::parse((string) $row->release_started_at);
        if ($started->gt(now()->subHours(self::QUIET_HOURS))) {
            return 0;
        }
        $ids = Incident::query()->whereIn('status', Incident::OPEN)->where('ongoing', false)->where('last_seen_at', '<', $started)->pluck('id')->all();
        if ($ids === []) {
            return 0;
        }
        Incident::query()->whereIn('id', $ids)->update(['status' => 'fixed', 'fixed_in' => (string) $row->release, 'fixed_at' => now(), 'regressed_at' => null, 'updated_at' => now()]);
        app(AuditLogger::class)->record('watchtower.problem.fixed_by_release', metadata: ['release' => (string) $row->release, 'count' => count($ids)], severity: 'notice');

        return count($ids);
    }
}
