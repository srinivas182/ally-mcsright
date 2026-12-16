<?php

declare(strict_types=1);

namespace Modules\Core\Identity\Security;

use App\Models\User;
use Carbon\CarbonImmutable;
use Modules\Core\Tenancy\Models\Tenant;

/**
 * Who must use a second factor (specs/core/02, Sprint 4A review; SX3). A passkey counts as a second factor (it is
 * phishing-resistant on its own) and is offered first. No text-message codes are offered.
 *
 * 16 Dec 2026 (owner's decision): a second step is always optional. Nobody, owners, HQ staff and money access
 * included, is forced to set one up; everyone is offered it ("Sign in faster next time", with "Not now"). The only
 * exception is a brokerage that turns on "require two-step sign-in now" for its own people. Before this, owners, HQ
 * staff and finance access needed one from day one and everyone else after GRACE_DAYS.
 */
final class TwoFactorPolicy
{
    public const GRACE_DAYS = 14;

    /** UI2: the longest a test-period pause may run. */
    public const MAX_PAUSE_DAYS = 30;

    /**
     * The end of a test-period pause (SECURITY_TWO_FACTOR_PAUSED_UNTIL), or null when there is none, it has ended, or
     * it is set further ahead than MAX_PAUSE_DAYS (then it is ignored, so it can never be left on by accident).
     */
    public static function pausedUntil(): ?CarbonImmutable
    {
        $raw = config('core.two_factor_paused_until');
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        try {
            $until = CarbonImmutable::parse(trim($raw))->endOfDay();
        } catch (\Throwable) {
            return null;
        }

        return $until->isFuture() && $until->lte(CarbonImmutable::now()->addDays(self::MAX_PAUSE_DAYS)->endOfDay()) ? $until : null;
    }

    /** Whether the second factor is needed: only when the brokerage turned on "require two-step sign-in now". */
    public function requiresNow(User $user): bool
    {
        return (bool) Tenant::query()->whereKey($user->tenant_id)->value('require_two_factor');
    }

    public function satisfied(User $user): bool
    {
        return ($user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null)
            || $user->passkeys()->exists();
    }

    /** Must set one up before doing anything else: their brokerage requires it, they have none, and no test pause. */
    public function mustSetUpNow(User $user): bool
    {
        return ! $this->satisfied($user) && self::pausedUntil() === null && $this->requiresNow($user);
    }

    /**
     * Whole days left to set one up (at least 1 on the last day): only while a test-period pause holds back a
     * brokerage's own requirement; null otherwise (nothing is counted down when it is optional).
     */
    public function daysLeft(User $user): ?int
    {
        $paused = self::pausedUntil();
        if ($paused === null || $this->satisfied($user) || ! $this->requiresNow($user)) {
            return null;
        }

        return max(1, (int) ceil(CarbonImmutable::now()->diffInHours($paused) / 24));
    }
}
