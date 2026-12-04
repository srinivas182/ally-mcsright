<?php

declare(strict_types=1);

namespace Modules\Core\Identity;

use App\Models\User;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Tenancy\TenantContext;
use Throwable;

/**
 * RC1: recruiters (no license) recruit agents, sit in the genealogy and earn revenue share from their downline's
 * deals. They never hold leads or deals and pay no fee or seat, so they see only their own area: their join link and
 * network, revenue share, their money and their own account. Compensation tells Core who is a recruiter
 * (`core.is_recruiter`), so Core needs no dependency on it.
 */
final class RecruiterArea
{
    /** Where a recruiter lands: their join link, downline and earnings. */
    public const HOME = '/my-network';

    /** The pages (and their actions) a recruiter may open. */
    public const PATHS = ['/my-network', '/revenue-share', '/my-money', '/settings/profile', '/settings/password', '/settings/security', '/settings/appearance',
        '/settings/two-factor', '/user', '/two-factor-challenge', '/confirm-password', '/email', '/logout', '/notifications', '/help', '/language'];

    public static function is(?User $user): bool
    {
        // Only agents can be recruiters, and only inside a brokerage (not on shared hosts such as sign-in).
        if ($user === null || $user->kind !== UserKind::Agent || ! app()->bound('core.is_recruiter') || ! app(TenantContext::class)->check()) {
            return false;
        }
        try {
            return (bool) (app('core.is_recruiter'))($user->id);
        } catch (Throwable) {
            return false;
        }
    }

    public static function allows(User $user, string $path): bool
    {
        if (! self::is($user)) {
            return true;
        }
        $path = '/'.ltrim((string) parse_url($path, PHP_URL_PATH), '/');
        foreach (self::PATHS as $p) {
            if ($path === $p || str_starts_with($path, $p.'/')) {
                return true;
            }
        }

        return false;
    }
}
