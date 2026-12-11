<?php

declare(strict_types=1);

namespace Modules\Billing\Signup;

use Modules\Billing\PaymentSettings;
use Modules\Roster\Brokerage\BrokerageLicences;
use Modules\Roster\Verification\ServiceVerifier;

/**
 * LV1/LV2: the licences given at sign-up, checked against the states' public records (BrokerageLicences::assess):
 * - active: confirmed; boards in that state can be chosen. A different last name is let through and marked for HQ.
 * - not found, suspended, expired or inactive: sign-up stops (B1: no active license, no sign-up).
 * - a state without a license list here is checked with ARELLO when HQ turned it on (B5); failing that, the form can be finished, but nothing is charged or set up until HQ confirms the
 *   license with the state (Signups::checkout holds it; HQ › Sign-ups confirms it).
 * - "test" passes while payments are in test mode.
 */
final class LicenceCheck
{
    public function __construct(private readonly PaymentSettings $payments) {}

    /**
     * @return array{state: string, number: string, status: string, method: string, review: bool, error: string|null, notice: string|null, confirm: string|null, expires_on: string|null, checked_at: string, name_on_file: array{first: string, last: string, display: string}|null, legal_name: string|null}
     */
    public function check(string $state, string $stateName, string $number, string $ownerName, bool $isNew = false, bool $withoutLicence = false, bool $goesByOtherName = false): array
    {
        $state = strtoupper($state);
        $number = mb_substr(trim($number), 0, 40);
        // B1 (broker feedback, Dec 2026): no active license, no sign-up. The law requires an active license to act as a
        // brokerage, so a license the state's records show as not found, expired, inactive or suspended stops here.
        $found = BrokerageLicences::assess($state, $stateName, $number, $ownerName, false, $this->payments->summary()['mode'] === 'test');
        $confirm = null;
        if (in_array($found['status'], ['not_found', 'new', 'suspended', 'expired', 'inactive'], true)) {
            $what = $found['status'] === 'not_found' ? "We could not find {$stateName} license {$number} in the state's records."
                : "The state's records show {$stateName} license {$number} as {$found['status']}.";
            $found['blocking'] = true;
            $found['message'] = $what.' An active real estate license is required to sign up. Check the number on your license'
                .($found['status'] === 'not_found' ? ' (a license issued in the last few days can take a day to appear)' : '').', or contact us if the state\'s records are wrong.';
        }
        // A state whose records RightAlly can't read yet: HQ confirms the license with the state before anything is charged.
        $review = $found['status'] === 'unchecked';
        // Name check (Dec 2026): where the state's list gives the licensee's name, the person signs up in that name.
        // No name on file: let through and marked for HQ (or the broker, for agents) to check.
        $nameOnFile = null;
        $legalName = null;
        if ($found['status'] === 'active' && trim($ownerName) !== '') {
            $nameOnFile = ServiceVerifier::nameOnFile($state, $number);
            $words = preg_split('/\s+/', trim($ownerName)) ?: [];
            $typedFirst = (string) ($words[0] ?? '');
            $typedLast = count($words) > 1 ? (string) end($words) : '';
            if ($nameOnFile === null) {
                $review = true;
            } elseif (! ServiceVerifier::sameName($typedFirst, $typedLast, $nameOnFile)) {
                if ($goesByOtherName) {
                    // Broker feedback (Dec 2026): many people go by another name (Bob for Robert, a married name). The name
                    // typed is used on the website and in emails; the license's name is kept as the legal name. When the
                    // last names differ too, HQ (or the broker, for agents) checks it.
                    $legal = $legalName = $nameOnFile['display'];
                    $review = $review || ! ServiceVerifier::sameName((string) $nameOnFile['first'], $typedLast, $nameOnFile);
                    $found['message'] = "We'll show {$ownerName} on your website and in your emails, and keep {$legal} (the name on your license) as your legal name for taxes and records.";
                } else {
                    $found['blocking'] = true;
                    $found['message'] = "{$stateName} license {$number} is issued to {$nameOnFile['display']}. Your name must match your license: use {$nameOnFile['display']}, or tick \"I go by a different name\" if people know you by another name.";
                }
            }
        }

        return ['state' => $state, 'number' => $number, 'status' => $found['status'], 'method' => match ($found['status']) {
            'test' => 'test', 'unchecked' => 'none', default => ServiceVerifier::coverage($state) === 'arello' ? 'arello' : 'state_data'
        },
            'review' => $review, 'error' => $found['blocking'] ? $found['message'] : null, 'notice' => $found['blocking'] ? null : $found['message'], 'confirm' => $confirm,
            'expires_on' => $found['expires_on'], 'checked_at' => now()->toIso8601String(), 'name_on_file' => $nameOnFile,
            'legal_name' => $legalName];
    }

    /**
     * A company license (Dec 2026): checked like any license, then against the firm on file in the state's list:
     * - its designated broker must be the owner's license, where the list says (else sign-up stops: only the firm's
     *   designated broker can sign it up);
     * - the brokerage name must be the firm's name on the license (owner, 11 Dec 2026); firm_name_on_file has it.
     *
     * @return array<string, mixed> as check(), plus firm_name_on_file
     */
    public function checkFirm(string $state, string $stateName, string $number, string $brokerage, string $brokerNumber): array
    {
        $r = $this->check($state, $stateName, $number, '') + ['firm_name_on_file' => null];
        if ($r['error'] !== null || $r['status'] !== 'active') {
            return $r;
        }
        $firm = ServiceVerifier::firmOnFile($state, $number);
        if ($firm === null) {
            return $r;
        }
        if ($firm['designated'] !== null && trim($brokerNumber) !== '' && ServiceVerifier::norm($firm['designated']) !== ServiceVerifier::norm($brokerNumber)) {
            $r['error'] = "{$stateName} company license {$number} lists a different designated broker in the state's records (license {$firm['designated']}), not your license {$brokerNumber}. Only the firm's designated broker can sign the firm up. If you became its designated broker recently, contact us.";

            return $r;
        }
        if ($firm['name'] !== null && trim($brokerage) !== '' && ! ServiceVerifier::sameFirm($brokerage, $firm['name'])) {
            // Owner's decision (11 Dec 2026): like the owner's own name, the brokerage name must be the one on its company
            // license. A trade name can still be shown on the website later (Settings › Website).
            $nice = ServiceVerifier::firmDisplay($firm['name']);
            $r['firm_name_on_file'] = $nice;
            $r['error'] = "{$stateName} company license {$number} is issued to {$nice}. Your brokerage name must be the name on your company license. You can show a different name on your website later.";

            return $r;
        }

        return $r;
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
