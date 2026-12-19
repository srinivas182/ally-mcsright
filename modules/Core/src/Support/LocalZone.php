<?php

declare(strict_types=1);

namespace Modules\Core\Support;

use App\Models\User;
use Modules\Core\Tenancy\TenantContext;
use Throwable;

/**
 * The time zone a person works in: their own if they set one, else their brokerage's, else US Central (QA 18 Dec,
 * Dinakar BUG-025: "Remind me Friday" was 9am US Eastern for a Texas agent, because some places fell back to Eastern).
 */
final class LocalZone
{
    public const DEFAULT = 'America/Chicago';

    public static function of(?User $user = null): string
    {
        if ($user !== null && $user->timezone !== null && $user->timezone !== '') {
            return (string) $user->timezone;
        }

        return self::brokerage();
    }

    public static function brokerage(): string
    {
        try {
            $tenants = app(TenantContext::class);

            return $tenants->check() ? ((string) ($tenants->current()->timezone ?: self::DEFAULT)) : self::DEFAULT;
        } catch (Throwable) {
            return self::DEFAULT;
        }
    }
}
