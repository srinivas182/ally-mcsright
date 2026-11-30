<?php

declare(strict_types=1);

namespace Modules\Billing\Signup;

use Modules\Billing\PaymentSettings;
use Modules\Roster\Brokerage\BrokerageLicences;
use Modules\Roster\Verification\ServiceVerifier;
use Throwable;

/**
 * LV1/LV2: the licences given at sign-up, checked against the states' public records (BrokerageLicences::assess):
 * - active: confirmed; boards in that state can be chosen. A different last name is let through and marked for HQ.
 * - not found, suspended, expired or inactive (LV3): they are asked "Continue without a licence?". Yes: no boards, landing page
 *   designs; a licence not found is kept as "new" and checked again every day (HQ can confirm it by hand), so the
 *   website can be a landing page meanwhile; a suspended one keeps the website "coming soon".
 * - a state without records here: let through, boards allowed, marked for HQ to check by hand.
 * - "test" passes while payments are in test mode.
 */
final class LicenceCheck
{
    public function __construct(private readonly PaymentSettings $payments) {}

    /**
     * @return array{state: string, number: string, status: string, method: string, review: bool, error: string|null, notice: string|null, confirm: string|null, expires_on: string|null, checked_at: string}
     */
    public function check(string $state, string $stateName, string $number, string $ownerName, bool $isNew = false, bool $withoutLicence = false): array
    {
        $state = strtoupper($state);
        $number = mb_substr(trim($number), 0, 40);
        $found = BrokerageLicences::assess($state, $stateName, $number, $ownerName, $isNew || $withoutLicence, $this->payments->summary()['mode'] === 'test');
        // LV3: a licence that is not active asks "Continue without a licence?" instead of going on (or stopping).
        $confirm = null;
        $status = $found['status'];
        if (in_array($status, ['not_found', 'suspended', 'expired', 'inactive'], true)) {
            $what = $status === 'not_found' ? "We could not find {$stateName} licence {$number} in the state's records."
                : "The state's records show {$stateName} licence {$number} as {$status}.";
            $found['blocking'] = false;
            $found['message'] = $withoutLicence && $status !== 'not_found'
                ? "{$what} Your website stays as a \"coming soon\" page until you have an active licence. You can set everything else up."
                : null;
            $confirm = $withoutLicence ? null : $what;
        }
        if ($found['status'] === 'new') {
            $found['message'] = "We will keep checking {$stateName} licence {$number} with the state. Until it is confirmed, your website is a landing page about your brokerage, without listings.";
        }
        $review = in_array($found['status'], ['unchecked', 'new'], true);
        if ($found['status'] === 'active') {
            try {
                $last = (string) collect(preg_split('/\s+/', trim($ownerName)) ?: [])->last();
                $onFile = app(ServiceVerifier::class)->lookup($state, $number, $last)['last_name'];
                $review = $onFile !== null && $last !== '' && ! str_contains(mb_strtolower($onFile), mb_strtolower($last)) && ! str_contains(mb_strtolower($last), mb_strtolower($onFile));
            } catch (Throwable) {
                $review = false;
            }
        }

        return ['state' => $state, 'number' => $number, 'status' => $found['status'], 'method' => match ($found['status']) {
            'test' => 'test', 'unchecked', 'new' => 'none', default => 'state_data'
        },
            'review' => $review, 'error' => $found['blocking'] ? $found['message'] : null, 'notice' => $found['blocking'] ? null : $found['message'], 'confirm' => $confirm,
            'expires_on' => $found['expires_on'], 'checked_at' => now()->toIso8601String()];
    }

    /**
     * Whether boards in the licence's state can be chosen.
     *
     * @param  array<string, mixed>  $licence
     */
    public static function allowsBoards(array $licence): bool
    {
        return in_array((string) ($licence['status'] ?? ''), ['active', 'test', 'unchecked'], true);
    }
}
