<?php

declare(strict_types=1);

namespace Modules\Roster\Verification;

use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * B5 (broker feedback, Dec 2026): ARELLO license verification, through its data partner SourceRE
 * (`POST https://api.sourceredb.com/Search`, a bearer token, form fields). Used only for states whose own license
 * list RightAlly doesn't have, and only when HQ turned it on in Outside services › Agent license look-up.
 *
 * Only the license number, state and last name are sent. In Test mode ARELLO answers from its test records
 * (searchMode=test, e.g. JOHN Q DOE, Alabama 000012345) and nothing is charged. Answers are kept for a day, so a
 * person retrying the sign-up form doesn't pay for a second search.
 */
final class ArelloLookup
{
    public const URL = 'https://api.sourceredb.com/Search';

    /** ARELLO's words for a license status → ours. */
    private const STATUSES = [
        'active' => 'active', 'current' => 'active', 'valid' => 'active', 'licensed' => 'active',
        'expired' => 'expired', 'lapsed' => 'expired',
        'suspended' => 'suspended', 'revoked' => 'suspended', 'surrendered' => 'inactive', 'cancelled' => 'inactive', 'canceled' => 'inactive',
        'inactive' => 'inactive', 'retired' => 'inactive', 'deceased' => 'inactive',
    ];

    public function __construct(private readonly Http $http) {}

    /**
     * @param  array<string, string>  $keys
     * @return array{status: string, expires_on: string|null, last_name: string|null}
     */
    public function lookup(string $state, string $number, string $lastName, array $keys, string $mode): array
    {
        $token = trim((string) ($keys['api_key'] ?? ''));
        if ($token === '') {
            throw new RuntimeException('ARELLO has no API token in Outside services.');
        }
        $state = strtoupper($state);
        $key = 'arello:'.$mode.':'.$state.':'.ServiceVerifier::norm($number).':'.mb_strtolower($lastName);

        /** @var array{status: string, expires_on: string|null, last_name: string|null} */
        return Cache::remember($key, now()->addDay(), function () use ($token, $state, $number, $lastName, $mode): array {
            $response = $this->http->withToken($token)->acceptJson()->asForm()->timeout(15)->post(self::URL, array_filter([
                'jurisdiction' => $state, 'licenseNumber' => trim($number), 'lastName' => trim($lastName),
                'searchMode' => $mode === 'live' ? 'live' : 'test',
            ], fn (string $v): bool => $v !== ''));
            if (! $response->successful()) {
                throw new RuntimeException('ARELLO answered '.$response->status().'.');
            }

            return self::read((array) $response->json(), $number);
        });
    }

    /**
     * ARELLO's answer → our look-up result. The record whose number matches is used; no match is "not found".
     *
     * @param  array<mixed>  $body
     * @return array{status: string, expires_on: string|null, last_name: string|null}
     */
    public static function read(array $body, string $number): array
    {
        $rows = self::rows($body);
        $want = ServiceVerifier::norm($number);
        foreach ($rows as $row) {
            $row = array_change_key_case($row, CASE_LOWER);
            if (ServiceVerifier::norm((string) ($row['licensenumber'] ?? $row['license_number'] ?? $row['number'] ?? '')) !== $want) {
                continue;
            }
            $word = mb_strtolower(trim((string) ($row['licensestatus'] ?? $row['status'] ?? '')));
            $status = self::STATUSES[$word] ?? (str_contains($word, 'active') && ! str_contains($word, 'inactive') ? 'active' : 'inactive');
            $expires = trim((string) ($row['licenseexpirationdate'] ?? $row['expirationdate'] ?? ''));
            $expiresOn = $expires !== '' && ($t = strtotime($expires)) !== false ? date('Y-m-d', $t) : null;
            if ($status === 'active' && $expiresOn !== null && $expiresOn < now()->toDateString()) {
                $status = 'expired';
            }
            $last = trim((string) ($row['lastname'] ?? $row['last_name'] ?? ''));

            return ['status' => $status, 'expires_on' => $expiresOn, 'last_name' => $last !== '' ? mb_substr($last, 0, 80) : null];
        }

        return ['status' => 'not_found', 'expires_on' => null, 'last_name' => null];
    }

    /**
     * The license records in ARELLO's answer, whether it is a list or wraps one ("results", "data", "licenses").
     *
     * @param  array<mixed>  $body
     * @return list<array<string, mixed>>
     */
    private static function rows(array $body): array
    {
        if (array_is_list($body)) {
            return array_values(array_filter($body, 'is_array'));
        }
        foreach ($body as $k => $v) {
            if (is_array($v) && in_array(mb_strtolower((string) $k), ['results', 'result', 'data', 'licenses', 'licensees', 'records', 'items'], true)) {
                return self::rows($v);
            }
        }

        return isset($body['licenseNumber']) || isset($body['LicenseNumber']) ? [$body] : [];
    }
}
