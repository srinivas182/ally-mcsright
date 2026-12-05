<?php

declare(strict_types=1);

return [
    // Agents pay RightAlly directly by default for every brokerage (owner decision, 10A-2). HQ can change
    // it in the console; this only sets the first value. Tests of other modules run with it off.
    'agent_pays_default' => (bool) env('BILLING_AGENT_PAYS_DEFAULT', true),
    // 1099-NEC threshold for years after 2026 (indexed for inflation from 2027; HQ updates it each year).
    'nec_threshold_cents' => (int) env('BILLING_NEC_THRESHOLD_CENTS', 200_000),
    // Sign-up: an address with its own DNS record somewhere else is not offered (off in tests: no DNS there).
    'signup_dns_check' => (bool) env('BILLING_SIGNUP_DNS_CHECK', true),
    // Grace period (Dec 2026): where agents pay for their seat, an agent without one keeps their website enquiries this
    // many days (from the latest of this date, when they joined and when their last plan ended) before they go to the broker.
    'no_seat_grace_days' => (int) env('BILLING_NO_SEAT_GRACE_DAYS', 14),
    'no_seat_from' => (string) env('BILLING_NO_SEAT_FROM', '2026-12-05'),
];
