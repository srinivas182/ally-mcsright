<?php

declare(strict_types=1);

namespace Modules\Transactions\Deadlines;

/**
 * QA 28 Dec (Story 8 #21 and its retest): a missed key date in plain words. "Earnest money due" was due 12/22, the
 * "Option period ends" ended 12/26, and "Order title (target)" was planned for 12/21: never "due was due" or
 * "ends was due".
 */
final class MissedWording
{
    public static function phrase(string $label, string $date): string
    {
        $label = trim($label);
        if (preg_match('/^(.*\S)\s+\(target\)$/i', $label, $m) === 1) {
            return "{$m[1]} was planned for {$date}";
        }
        if (preg_match('/^(.*\S)\s+ends$/i', $label, $m) === 1) {
            return "{$m[1]} ended {$date}";
        }

        return (string) preg_replace('/\s+due$/i', '', $label)." was due {$date}";
    }
}
