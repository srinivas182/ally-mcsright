<?php

declare(strict_types=1);

namespace Modules\Roster\Verification;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Core\Services\OutsideServices;
use Modules\Core\Support\Connections;
use RuntimeException;

/**
 * Licence look-up through the provider HQ chose in Outside services → Agent licence look-up (LN4, B5):
 *
 * - State public licence data (recommended, free): the licence lists states publish (Texas and Florida download
 *   daily; HQ uploads others, such as Mississippi, which has no download in HQ › License data). A state without a list answers "unknown", so HQ checks by hand.
 * - ARELLO: the state's own list first, then ARELLO (paid) for states without one.
 * - Typed in by hand: no automatic checks; staff verify.
 */
final class ServiceVerifier implements LicenceVerifier
{
    public function configured(): bool
    {
        $active = app(OutsideServices::class)->active('licence_lookup');
        if ($active !== null) {
            return in_array($active['provider'], ['state_data', 'arello'], true);
        }

        // LV2: the free state records are used until HQ sets up licence look-up itself (and switching it off stops it).
        return ! DB::connection(Connections::control())->table('outside_services')->where('tenant_id', 0)->where('service', 'licence_lookup')->exists();
    }

    public function method(): string
    {
        return 'state_data';
    }

    public function lookup(string $state, string $number, string $lastName): array
    {
        $db = DB::connection(Connections::control());
        $state = strtoupper($state);
        if (! $db->table('licence_records')->where('state', $state)->exists()) {
            // B5: no list for this state: ARELLO when HQ turned it on, else HQ checks by hand ("unknown").
            $arello = self::arello();

            return $arello !== null ? app(ArelloLookup::class)->lookup($state, $number, $lastName, $arello['keys'], $arello['mode'])
                : ['status' => 'unknown', 'expires_on' => null, 'last_name' => null];
        }
        $row = $db->table('licence_records')->where('state', $state)->where('number', self::norm($number))->first();
        if ($row === null) {
            return ['status' => 'not_found', 'expires_on' => null, 'last_name' => null];
        }
        $expired = $row->expires_on !== null && (string) $row->expires_on < now()->toDateString();

        return ['status' => $expired ? 'expired' : (string) $row->status, 'expires_on' => $row->expires_on !== null ? substr((string) $row->expires_on, 0, 10) : null,
            'last_name' => $row->last_name !== null ? (string) $row->last_name : null];
    }

    /**
     * Name check (Dec 2026): the person's name as the state's list gives it, split into first and last name ("DOE,
     * JANE MARIE" or "JANE MARIE DOE" → Jane / Doe), or null when the list has no name for that license.
     *
     * @return array{first: string, last: string, display: string}|null
     */
    public static function nameOnFile(string $state, string $number): ?array
    {
        $row = DB::connection(Connections::control())->table('licence_records')->where('state', strtoupper($state))->where('number', self::norm($number))
            ->first(['last_name', 'full_name']);
        if ($row === null) {
            return null;
        }
        $full = trim((string) ($row->full_name ?? ''));
        $last = trim((string) ($row->last_name ?? ''));
        $first = '';
        if (str_contains($full, ',')) {
            [$l, $rest] = array_map('trim', explode(',', $full, 2));
            $last = $last !== '' ? $last : $l;
            $first = (string) (preg_split('/\s+/', $rest)[0] ?? '');
        } elseif ($full !== '') {
            $words = preg_split('/\s+/', $full) ?: [];
            // One word is only a surname (or a firm): no first name to check.
            $first = count($words) > 1 ? (string) $words[0] : '';
            $last = $last !== '' ? $last : (string) end($words);
        }
        if ($first === '' || $last === '') {
            return null;
        }
        $nice = static fn (string $w): string => mb_convert_case(mb_strtolower($w), MB_CASE_TITLE);

        return ['first' => $nice($first), 'last' => $nice($last), 'display' => $nice($first).' '.$nice($last)];
    }

    /**
     * Firm check (Dec 2026): a company license as the state's list gives it: the firm's name and, where the list says,
     * its designated (responsible) broker's license number (Texas: a firm's "Related License Number"). Null when the
     * number isn't in the list.
     *
     * @return array{name: string|null, designated: string|null}|null
     */
    public static function firmOnFile(string $state, string $number): ?array
    {
        $row = DB::connection(Connections::control())->table('licence_records')->where('state', strtoupper($state))->where('number', self::norm($number))
            ->first(['full_name', 'sponsor']);
        if ($row === null) {
            return null;
        }
        $name = trim((string) ($row->full_name ?? ''));

        return ['name' => $name !== '' ? $name : null, 'designated' => $row->sponsor !== null && (string) $row->sponsor !== '' ? (string) $row->sponsor : null];
    }

    /** A firm's name as people write it: "OAK REALTY GROUP LLC" → "Oak Realty Group LLC". */
    public static function firmDisplay(string $name): string
    {
        $nice = mb_convert_case(mb_strtolower(trim($name)), MB_CASE_TITLE);

        return (string) preg_replace_callback('/\b(Llc|Pllc|Lp|Llp)\b/', fn (array $m): string => strtoupper($m[1]), $nice);
    }

    /**
     * Whether a brokerage name is the firm's name on its license, ignoring case, spaces, punctuation, "The" and company
     * endings (LLC, Inc, Corp …): "Oak Realty" matches "Oak Realty LLC". QA 15 Dec (Lakshmi B003): every other word must
     * match too, so "HomeRock" is not "Homerock Realty LLC" and "Oak Realty" is not "Oak Realty Group LLC" (owner's
     * decision, 11 Dec 2026: the brokerage name is the name on its company license).
     */
    public static function sameFirm(string $typed, string $onFile): bool
    {
        $n = static function (string $s): string {
            $s = mb_strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s));
            $s = (string) preg_replace('/[^a-z0-9 ]/', ' ', str_replace(['l.l.c', '&'], ['llc', ' and '], $s));
            $words = array_filter(preg_split('/\s+/', $s) ?: [], fn (string $w): bool => $w !== '' && ! in_array($w, ['the', 'llc', 'pllc', 'inc', 'incorporated', 'corp', 'corporation', 'co', 'company', 'ltd', 'lp', 'llp', 'dba'], true));

            return implode('', $words);
        };
        $a = $n($typed);
        $b = $n($onFile);

        return $a !== '' && $a === $b;
    }

    /**
     * Whether a typed name is the license's name: first and last name, ignoring case, accents, punctuation and middle names.
     *
     * @param  array{first: string, last: string, display: string}  $onFile
     */
    public static function sameName(string $typedFirst, string $typedLast, array $onFile): bool
    {
        $n = static fn (string $s): string => (string) preg_replace('/[^a-z]/', '', mb_strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s)));

        return $n($typedFirst) !== '' && $n($typedFirst) === $n($onFile['first']) && $n($typedLast) === $n($onFile['last']);
    }

    /**
     * B5: how a state's licenses are checked: "state_data" (its list is loaded), "arello" (no list; ARELLO is on) or
     * "hq" (no list and no ARELLO: HQ confirms each sign-up's license by hand).
     */
    public static function coverage(string $state): string
    {
        if (DB::connection(Connections::control())->table('licence_records')->where('state', strtoupper($state))->exists()) {
            return 'state_data';
        }

        return self::arello() !== null ? 'arello' : 'hq';
    }

    /**
     * ARELLO's account when HQ chose it in Outside services and it isn't switched off.
     *
     * @return array{keys: array<string, string>, mode: string}|null
     */
    public static function arello(): ?array
    {
        $active = app(OutsideServices::class)->active('licence_lookup');

        return $active !== null && $active['provider'] === 'arello' && in_array($active['mode'], ['test', 'live'], true)
            ? ['keys' => $active['keys'], 'mode' => $active['mode']] : null;
    }

    /** A license number as the lists keep it: letters and digits only, upper case, no leading zeros. */
    public static function norm(string $number): string
    {
        // Dec 2026 (owner): Florida prints a type before the number (BK broker, SL sales associate, BL broker associate);
        // the state's list has the digits only. Company licenses (CQ) keep their letters: they are loaded both ways.
        $n = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $number));

        return ltrim((string) preg_replace('/^(BK|SL|BL)(?=\d)/', '', $n), '0');
    }

    /**
     * B3: the active licensees a license sponsors in the state's list (the agents working under a firm or broker), or
     * null when the state's list does not say who sponsors whom.
     *
     * @return list<array{number: string, name: string, type: string|null}>|null
     */
    public static function sponsored(string $state, string $number, int $limit = 2000): ?array
    {
        $db = DB::connection(Connections::control());
        $state = strtoupper($state);
        if (! $db->table('licence_records')->where('state', $state)->whereNotNull('sponsor')->exists()) {
            return null;
        }

        return array_values($db->table('licence_records')->where('state', $state)->where('sponsor', self::norm($number))->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('expires_on')->orWhere('expires_on', '>=', now()->toDateString()))->orderBy('full_name')->limit($limit)
            ->get(['number', 'full_name', 'type'])->map(fn (object $r): array => ['number' => (string) $r->number, 'name' => (string) ($r->full_name ?? ''), 'type' => $r->type !== null ? (string) $r->type : null])->all());
    }

    /** License kinds that come from a state's extra file (Florida corporations), so the main file never removes them. */
    public const EXTRA_TYPES = ['CQ'];

    /**
     * Loads a state's published licence list (CSV text). See loadFile().
     */
    public static function load(string $state, string $csv): int
    {
        $tmp = tempnam(sys_get_temp_dir(), 'lic');
        file_put_contents($tmp, $csv);
        try {
            return self::loadFile($state, $tmp);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Loads a state's published licence list from a CSV file, read a row at a time (the Texas list has hundreds of
     * thousands of licences). Columns are found by name (licence number, last name or name, status, expiration), or
     * given by position for files without a header row ($columns: number, name, status, expires). The state's earlier
     * list is replaced only when the new one loads, writing only what changed (Dec 2026). Returns how many licences there are.
     *
     * @param  array{number: int, name: int, status: int, expires: int|null}|null  $columns
     * @param  string|null  $extraPrefix  a second file for the same state (Florida's company licenses, "CQ"): added to the
     *                                    state's list (not replacing it), each license stored as "CQ1034561" and as
     *                                    "1034561" (when that number is free), with type CQ
     */
    public static function loadFile(string $state, string $path, ?array $columns = null, ?string $extraPrefix = null): int
    {
        $fh = fopen($path, 'r');
        if ($fh === false) {
            return 0;
        }
        // Comma, tab, semicolon or pipe separated (states publish all of these).
        $line = (string) fgets($fh);
        $d = ',';
        foreach (["\t", ';', '|'] as $c) {
            if (substr_count($line, $c) > substr_count($line, $d)) {
                $d = $c;
            }
        }
        rewind($fh);
        $first = fgetcsv($fh, 0, $d, '"', '');
        if (! is_array($first)) {
            fclose($fh);

            return 0;
        }
        $num = $last = $name = $status = $exp = $type = $sponsor = null;
        $header = true;
        if ($columns !== null) {
            ['number' => $num, 'name' => $name, 'status' => $status, 'expires' => $exp] = $columns;
            // A file given by position may still start with a header row: skip it when its number column is not a number.
            $header = preg_match('/\d/', (string) ($first[$num] ?? '')) !== 1;
        } else {
            $head = array_map(fn ($h) => mb_strtolower(trim((string) $h)), $first);
            // Each name is tried across all columns before the next, so "license number" wins over "phone number".
            $col = function (array $names) use ($head): ?int {
                foreach ($names as $n) {
                    foreach ($head as $i => $h) {
                        if ($h === $n || str_contains($h, $n)) {
                            return $i;
                        }
                    }
                }

                return null;
            };
            $num = $col(['license number', 'licence number', 'license_number', 'licensenumber', 'license #', 'lic #', 'license no', 'number']);
            $last = $col(['last name', 'last_name', 'lastname', 'surname']);
            $name = $col(['full name', 'full_name', 'licensee name', 'licensee', 'name']);
            $status = $col(['primary status', 'license status', 'status']);
            $exp = $col(['expiration', 'expiry', 'expire']);
            // B3: the license type and who sponsors it (Texas: "Related License Number" is an agent's sponsor).
            $type = $col(['license type', 'licence type', 'license_type', 'lic type']);
            $sponsor = $col(['related license number', 'related_license_number', 'sponsor license', 'sponsoring broker license', 'sponsor', 'employer license', 'employing broker']);
        }
        if ($num === null || $status === null) {
            fclose($fh);

            return 0;
        }
        $state = strtoupper($state);
        $now = now();
        $db = DB::connection(Connections::control());
        // Dec 2026: only what changed is written. Deleting and re-adding every license each night wrote ~1 GB a day to
        // MySQL's binary log and filled the disk; most nights only a few hundred licenses change.
        try {
            $db->transaction(function () use ($db, $fh, $d, $first, $header, $num, $last, $name, $status, $exp, $type, $sponsor, $state, $now, $extraPrefix): void {
                $seen = [];
                $total = 0;
                $batch = [];
                $flush = function (array $batch) use ($db, $state, &$total): void {
                    $have = $db->table('licence_records')->where('state', $state)->whereIn('number', array_keys($batch))
                        ->get(['id', 'number', 'last_name', 'full_name', 'status', 'expires_on', 'type', 'sponsor'])->keyBy('number');
                    $new = [];
                    foreach ($batch as $number => $record) {
                        $old = $have->get((string) $number);
                        if ($old === null) {
                            $new[] = $record;

                            continue;
                        }
                        $changes = [];
                        foreach (['last_name', 'full_name', 'status', 'expires_on', 'type', 'sponsor'] as $k) {
                            $v = $record[$k] ?? null;
                            $v = $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : $v;
                            $was = $old->{$k} ?? null;
                            $a = $was === null ? '' : (string) $was;
                            $b = $v === null ? '' : (string) $v;
                            if ($k === 'expires_on') { // a date may come back as "2028-01-31 00:00:00"
                                [$a, $b] = [mb_substr($a, 0, 10), mb_substr($b, 0, 10)];
                            }
                            if ($a !== $b) {
                                $changes[$k] = $v;
                            }
                        }
                        if ($changes !== []) {
                            $db->table('licence_records')->where('id', $old->id)->update($changes + ['loaded_at' => $record['loaded_at']]);
                        }
                    }
                    if ($new !== []) {
                        $db->table('licence_records')->insertOrIgnore($new);
                    }
                    $total += count($batch);
                };
                $row = $header ? fgetcsv($fh, 0, $d, '"', '') : $first;
                while (is_array($row)) {
                    $record = self::record($row, $num, $last, $name, $status, $exp, $state, $now, $type, $sponsor);
                    if ($record !== null && $extraPrefix !== null) {
                        $record['type'] = $extraPrefix;
                        $digits = $record['number'];
                        $record['number'] = mb_substr($extraPrefix.$digits, 0, 40);
                        if (! isset($seen[$digits])) {
                            $db->table('licence_records')->insertOrIgnore([['number' => $digits] + $record]); // "1034561" too, when free
                            $seen[$digits] = true;
                        }
                    }
                    if ($record !== null) {
                        $batch[$record['number']] = $record;
                        $seen[$record['number']] = true;
                    }
                    $row = fgetcsv($fh, 0, $d, '"', '');
                    if (count($batch) >= 1000 || ($row === false && $batch !== [])) {
                        $flush($batch);
                        $batch = [];
                    }
                }
                if ($total === 0) {
                    throw new RuntimeException('No licenses in the file.'); // keep the state's last list
                }
                // Licenses no longer in the file are removed (the extra file only removes its own kind).
                $gone = [];
                $q = $db->table('licence_records')->where('state', $state)
                    ->when($extraPrefix !== null, fn ($w) => $w->where('type', $extraPrefix), fn ($w) => $w->where(fn ($x) => $x->whereNull('type')->orWhereNotIn('type', self::EXTRA_TYPES)));
                foreach ($q->orderBy('id')->lazyById(5000, 'id') as $r) {
                    if (! isset($seen[$r->number])) {
                        $gone[] = $r->id;
                    }
                    if (count($gone) >= 1000) {
                        $db->table('licence_records')->whereIn('id', $gone)->delete();
                        $gone = [];
                    }
                }
                if ($gone !== []) {
                    $db->table('licence_records')->whereIn('id', $gone)->delete();
                }
            });
            Cache::forever('licence-loaded:'.$state, $now->toIso8601String());
        } catch (RuntimeException) {
            fclose($fh);

            return 0;
        }
        fclose($fh);

        return $db->table('licence_records')->where('state', $state)->count();
    }

    /**
     * One licence from a row of a state's list, or null when the row has no licence number.
     *
     * @param  array<int, string|null>  $row
     * @return array{state: string, number: string, last_name: string|null, full_name: string|null, status: string, expires_on: string|null, loaded_at: \DateTimeInterface, type: string|null, sponsor: string|null}|null
     */
    private static function record(array $row, int $num, ?int $last, ?int $name, int $status, ?int $exp, string $state, \DateTimeInterface $now, ?int $type = null, ?int $sponsor = null): ?array
    {
        $n = self::norm((string) ($row[$num] ?? ''));
        if ($n === '') {
            return null;
        }
        $full = $name !== null ? trim((string) ($row[$name] ?? '')) : '';
        $lastName = $last !== null ? trim((string) ($row[$last] ?? '')) : (str_contains($full, ',') ? trim(explode(',', $full)[0]) : (string) collect(explode(' ', $full))->last());
        $s = mb_strtolower(trim((string) ($row[$status] ?? '')));
        $expires = null;
        if ($exp !== null && trim((string) ($row[$exp] ?? '')) !== '') {
            $expires = rescue(fn (): string => CarbonImmutable::parse((string) $row[$exp])->toDateString(), null, false);
        }

        return ['state' => $state, 'number' => mb_substr($n, 0, 40), 'last_name' => $lastName !== '' ? mb_substr($lastName, 0, 80) : null,
            'full_name' => $full !== '' ? mb_substr($full, 0, 160) : null,
            'status' => match (true) {
                str_contains($s, 'suspend') || str_contains($s, 'revok') => 'suspended', str_contains($s, 'expir') => 'expired',
                str_contains($s, 'inactive') || str_contains($s, 'cancel') || str_contains($s, 'null') || str_contains($s, 'void') || str_contains($s, 'deceas') || str_contains($s, 'relinq') => 'inactive',
                default => 'active',
            }, 'expires_on' => $expires, 'loaded_at' => $now,
            'type' => $type !== null && trim((string) ($row[$type] ?? '')) !== '' ? mb_substr(strtoupper(trim((string) $row[$type])), 0, 12) : null,
            'sponsor' => $sponsor !== null && ($sp = self::norm((string) ($row[$sponsor] ?? ''))) !== '' ? mb_substr($sp, 0, 40) : null];
    }
}
