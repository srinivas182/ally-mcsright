<?php

declare(strict_types=1);

namespace Modules\Billing\Support;

/**
 * The name the card statement and invoices show: "RightAlly Brokerage — Lone Star QA Realty". QA 16 Dec (Lakshmi B044):
 * a plan already called "RightAlly ..." is not given the word twice.
 */
final class ProductName
{
    public static function for(?string $plan, string $brokerage): string
    {
        $plan = trim((string) $plan) !== '' ? trim((string) $plan) : 'plan';

        return (str_starts_with(mb_strtolower($plan), 'rightally') ? $plan : 'RightAlly '.$plan).' — '.$brokerage;
    }
}
