<?php

declare(strict_types=1);

namespace Modules\Crm\Support;

/**
 * QA 30 Dec 2026 (B210): the name an automatic message greets someone by. "The Reeds" or "Mr" is not a first name, so
 * the message says "Hi there," instead of "Hi The,".
 */
final class Greeting
{
    private const NOT_NAMES = ['the', 'mr', 'mr.', 'mrs', 'mrs.', 'ms', 'ms.', 'dr', 'dr.', 'and', 'family', 'unknown', 'n/a', 'na', 'none', 'test', 'owner', 'resident', 'customer'];

    public static function name(?string $first): string
    {
        $first = trim((string) $first);

        return $first === '' || in_array(mb_strtolower($first), self::NOT_NAMES, true) || preg_match('/^\p{L}/u', $first) !== 1 ? 'there' : $first;
    }
}
