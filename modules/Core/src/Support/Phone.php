<?php

declare(strict_types=1);

namespace Modules\Core\Support;

use Closure;

/**
 * US phone numbers, one way everywhere (QA 16 Dec 2026: Deeksha B018, B021, B023; Lakshmi B040). A number is 10 digits
 * (an optional leading 1), with an area code and exchange that don't start with 0 or 1. It is kept and shown as
 * "(713) 555-0142", so the website, the email signature, the business card and the sign-up all read the same.
 */
final class Phone
{
    public const MESSAGE = 'Type a 10-digit US phone number, for example (713) 555-0142.';

    /** The 10 digits, or null when it is not a US number. */
    public static function digits(string $phone): ?string
    {
        if (preg_match('/^[0-9 ()+.\-]{7,30}$/', trim($phone)) !== 1) {
            return null;
        }
        $d = (string) preg_replace('/\D/', '', $phone);
        $d = strlen($d) === 11 && $d[0] === '1' ? substr($d, 1) : $d;

        return preg_match('/^[2-9]\d{2}[2-9]\d{6}$/', $d) === 1 ? $d : null;
    }

    public static function isUs(string $phone): bool
    {
        return self::digits($phone) !== null;
    }

    /** "(713) 555-0142" for a US number; anything else as it was typed. */
    public static function format(?string $phone): string
    {
        $phone = trim((string) $phone);
        $d = self::digits($phone);

        return $d === null ? $phone : '('.substr($d, 0, 3).') '.substr($d, 3, 3).'-'.substr($d, 6);
    }

    /** A validation rule: empty is fine (use "required" for that); anything typed must be a US number. */
    public static function rule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (trim((string) $value) !== '' && ! self::isUs((string) $value)) {
                $fail(self::MESSAGE);
            }
        };
    }
}
