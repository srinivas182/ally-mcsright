<?php

declare(strict_types=1);

namespace Modules\Core\Security;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Support\Connections;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * SEC1 (24 Dec 2026): blocks internet addresses that attack RightAlly, across every brokerage, office and website.
 *
 * - Trap addresses: paths no real person asks for (/wp-login.php, /.env, /.git/config …). Asking for one blocks the
 *   address straight away; only scanners looking for weak spots do that.
 * - Strikes: wrong passwords, sign-in lockouts and other signs of attack add strikes. STRIKES in STRIKE_MINUTES blocks
 *   the address for BLOCK_HOURS.
 * - Never blocked: private and local addresses (the server's own proxies) and SECURITY_ALLOW_IPS (the team's office).
 *
 * The block list lives in the control database (HQ › Security can lift a block) and each address's state is cached for
 * a minute, so checking it costs one cache read per request. If the cache or database is unreachable nobody is blocked:
 * the other defences (rate limits, sign-in checks) still stand, and the site keeps working.
 */
final class Shield
{
    public const STRIKES = 20;

    public const STRIKE_MINUTES = 10;

    public const BLOCK_HOURS = 24;

    /** Paths only scanners ask for (matched from the start of the path, lower case, no leading slash). */
    public const TRAPS = ['wp-login.php', 'wp-admin', 'wp-content', 'wp-includes', 'xmlrpc.php', '.env', '.git', '.svn', '.hg', '.ds_store',
        '.aws', '.ssh', '.htpasswd', '.htaccess', 'phpmyadmin', 'pma/', 'myadmin', 'adminer', 'phpinfo.php', 'info.php', 'server-status', 'cgi-bin',
        'vendor/phpunit', 'config.php', 'configuration.php', 'web.config', 'backup.sql', 'dump.sql', 'database.sql', 'actuator', 'boaform', 'shell.php',
        'eval-stdin.php', 'telescope', '_ignition', 'debug/default/view', 'solr/admin', 'owa/auth', 'autodiscover/autodiscover.xml'];

    /** Whether the path is a trap. */
    public static function isTrap(string $path): bool
    {
        $p = mb_strtolower(ltrim($path, '/'));
        foreach (self::TRAPS as $trap) {
            if ($p === rtrim($trap, '/') || str_starts_with($p, rtrim($trap, '/').'/') || ($trap[0] === '.' && str_starts_with($p, $trap))) {
                return true;
            }
        }

        return false;
    }

    /** Whether this address may never be blocked. */
    public static function protected(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return true;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true; // private, loopback or reserved: our own proxies and load balancer
        }
        $allow = array_values(array_filter(array_map('trim', explode(',', (string) config('core.shield_allow', '')))));

        return $allow !== [] && IpUtils::checkIp($ip, $allow);
    }

    public function isBlocked(string $ip): bool
    {
        if (self::protected($ip)) {
            return false;
        }
        try {
            return (bool) Cache::remember('shield:ip:'.$ip, 60, fn (): bool => DB::connection(Connections::control())->table('security_blocks')
                ->where('ip', $ip)->where('until', '>', now())->exists());
        } catch (Throwable) {
            return false;
        }
    }

    /** Counts a refused request against the block (shown to HQ). */
    public function refused(string $ip): void
    {
        try {
            DB::connection(Connections::control())->table('security_blocks')->where('ip', $ip)->increment('hits');
        } catch (Throwable) {
            // best effort
        }
    }

    /** Adds strikes for something suspicious; enough of them blocks the address. */
    public function strike(string $ip, string $why, int $weight = 1): void
    {
        if (self::protected($ip)) {
            return;
        }
        try {
            $key = 'shield:strikes:'.$ip;
            Cache::add($key, 0, now()->addMinutes(self::STRIKE_MINUTES));
            if ((int) Cache::increment($key, $weight) >= self::STRIKES) {
                $this->block($ip, $why);
                Cache::forget($key);
            }
        } catch (Throwable) {
            // best effort: never break the request that is being answered
        }
    }

    public function block(string $ip, string $why, ?int $hours = null, ?int $by = null): void
    {
        if (self::protected($ip)) {
            return;
        }
        $until = CarbonImmutable::now()->addHours($hours ?? self::BLOCK_HOURS);
        try {
            $db = DB::connection(Connections::control())->table('security_blocks');
            $known = (clone $db)->where('ip', $ip)->exists();
            $known
                ? (clone $db)->where('ip', $ip)->update(['reason' => mb_substr($why, 0, 160), 'until' => $until, 'blocked_by' => $by, 'updated_at' => now()])
                : (clone $db)->insert(['ip' => $ip, 'reason' => mb_substr($why, 0, 160), 'until' => $until, 'blocked_by' => $by, 'hits' => 0, 'created_at' => now(), 'updated_at' => now()]);
            Cache::forget('shield:ip:'.$ip);
            app(AuditLogger::class)->record('core.security.address_blocked', metadata: ['ip' => $ip, 'reason' => $why, 'until' => $until->toIso8601String(), 'by' => $by], severity: 'warning');
            event(new Events\AddressBlocked($ip, $why, $until, $by));
        } catch (Throwable) {
            // best effort
        }
    }

    public function unblock(string $ip, int $by): void
    {
        DB::connection(Connections::control())->table('security_blocks')->where('ip', $ip)->update(['until' => now(), 'updated_at' => now()]);
        Cache::forget('shield:ip:'.$ip);
        Cache::forget('shield:strikes:'.$ip);
        app(AuditLogger::class)->record('core.security.address_unblocked', metadata: ['ip' => $ip, 'by' => $by], severity: 'notice');
    }
}
