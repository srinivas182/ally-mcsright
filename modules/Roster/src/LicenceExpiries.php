<?php

declare(strict_types=1);

namespace Modules\Roster;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Core\Support\Connections;
use Modules\Roster\Brokerage\BrokerageLicences;
use Modules\Roster\Verification\ServiceVerifier;

/**
 * Every license at the brokerage with its expiry date, the soonest first (broker's request, Dec 2026): the
 * brokerage's own licenses, each agent on RightAlly (the date they entered, or the state's records when they left it
 * empty), and the agents the state's records list under the brokerage's licenses who aren't on RightAlly yet. Agents
 * with no license on file come last, so nobody is missed.
 */
final class LicenceExpiries
{
    /**
     * @return list<array{who: string, ulid: string|null, role: string, state: string|null, number: string|null, expires_on: string|null,
     *     days: int|null, level: string, on_rightally: bool, source: string}>
     */
    public function all(?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $control = DB::connection(Connections::control());
        $rows = [];
        $seen = [];

        $brokerage = app(BrokerageLicences::class)->all();
        // QA 15 Dec (Lakshmi B015): the owner's own broker license is shown as theirs, by name.
        $owners = User::query()->where('kind', UserKind::Owner)->where('status', UserStatus::Active)->get();
        $ownerNamed = fn (?string $holder): ?User => $holder === null ? null
            : $owners->first(fn (User $o): bool => mb_strtolower(trim($o->name)) === mb_strtolower(trim($holder)));
        foreach ($brokerage as $l) {
            $seen[strtoupper($l['state']).':'.ServiceVerifier::norm($l['number'])] = count($rows);
            $owner = $ownerNamed($l['holder']);
            $rows[] = $owner !== null
                ? $this->row($owner->name, null, 'Owner', $l['state'], $l['number'], $l['expires_on'], true, 'brokerage', $today)
                : $this->row((string) ($l['holder'] ?? 'Your brokerage'), null, 'Brokerage', $l['state'], $l['number'], $l['expires_on'], true, 'brokerage', $today);
        }

        $agents = User::query()->whereIn('kind', [UserKind::Agent, UserKind::Owner])->where('status', UserStatus::Active)->orderBy('first_name')->get();
        $creds = DB::connection(Connections::cell())->table('roster_credentials')->whereIn('user_id', $agents->pluck('id')->all())
            ->where('kind', 'licence')->where('status', 'current')->orderBy('id')->get()->groupBy('user_id');
        $recruiter = app()->bound('core.is_recruiter') ? app('core.is_recruiter') : null;
        foreach ($agents as $agent) {
            $mine = $creds->get($agent->id, collect());
            $role = $agent->isKind(UserKind::Owner) ? 'Owner' : 'Agent';
            if ($mine->isEmpty()) {
                if ($role === 'Owner') {
                    // An owner's license is usually the brokerage's, listed above under their name. QA 18 Dec (Lakshmi
                    // B015, B074): when it isn't, the owner is still listed, so the missing license is seen.
                    if (! collect($rows)->contains(fn (array $r): bool => $r['role'] === 'Owner' && $r['who'] === $agent->name)) {
                        $rows[] = $this->row($agent->name, null, 'Owner', null, null, null, true, 'none', $today);
                    }

                    continue;
                }
                if (! (is_callable($recruiter) && $recruiter($agent->id))) { // recruiters hold no license
                    $rows[] = $this->row($agent->name, $agent->ulid, 'Agent', null, null, null, true, 'none', $today);
                }

                continue;
            }
            foreach ($mine as $c) {
                $state = $c->state_code !== null ? strtoupper((string) $c->state_code) : null;
                $number = (string) $c->number;
                $expires = $c->expires_on !== null ? substr((string) $c->expires_on, 0, 10) : null;
                $source = 'entered';
                if ($expires === null && $state !== null) {
                    $onFile = $control->table('licence_records')->where('state', $state)->where('number', ServiceVerifier::norm($number))->value('expires_on');
                    $expires = $onFile !== null ? substr((string) $onFile, 0, 10) : null;
                    $source = $expires !== null ? 'state' : 'entered';
                }
                // QA 18 Dec (Lakshmi B074): an agent's license is always listed, even when its number matches the
                // brokerage's (a test license); only an owner's own copy of the brokerage's license is folded in.
                if ($role === 'Owner' && $state !== null && isset($seen[$state.':'.ServiceVerifier::norm($number)])) {
                    // Already listed (an owner's license kept as the brokerage's). QA 16 Dec (Lakshmi B015): when the owner
                    // entered the same number as the brokerage's, that line carries the owner's name, so they are never missing.
                    $at = $seen[$state.':'.ServiceVerifier::norm($number)];
                    if ($rows[$at]['role'] === 'Brokerage') {
                        $rows[$at]['who'] = $agent->name;
                        $rows[$at]['role'] = 'Owner';
                    }

                    continue;
                }
                if ($state !== null) {
                    $seen[$state.':'.ServiceVerifier::norm($number)] = count($rows);
                }
                $rows[] = $this->row($agent->name, $role === 'Owner' ? null : $agent->ulid, $role, $state, $number, $expires, true, $source, $today);
            }
        }

        // Agents the state lists under the brokerage's licenses who haven't joined RightAlly.
        foreach ($brokerage as $l) {
            $records = $control->table('licence_records')->where('state', strtoupper($l['state']))->where('sponsor', ServiceVerifier::norm($l['number']))
                ->where('status', 'active')->orderBy('expires_on')->limit(2000)->get(['number', 'full_name', 'expires_on']);
            foreach ($records as $r) {
                $key = strtoupper($l['state']).':'.$r->number;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = count($rows);
                $rows[] = $this->row(self::readable((string) ($r->full_name ?? '')), null, 'Agent', strtoupper($l['state']), self::shown($l['state'], (string) $r->number),
                    $r->expires_on !== null ? substr((string) $r->expires_on, 0, 10) : null, false, 'state', $today);
            }
        }

        usort($rows, fn (array $a, array $b): int => [$a['expires_on'] === null, $a['expires_on'] ?? '', $a['who']] <=> [$b['expires_on'] === null, $b['expires_on'] ?? '', $b['who']]);

        return $rows;
    }

    /**
     * @return array{who: string, ulid: string|null, role: string, state: string|null, number: string|null, expires_on: string|null,
     *     days: int|null, level: string, on_rightally: bool, source: string}
     */
    private function row(string $who, ?string $ulid, string $role, ?string $state, ?string $number, ?string $expires, bool $on, string $source, CarbonImmutable $today): array
    {
        $days = $expires !== null ? (int) $today->diffInDays(CarbonImmutable::parse($expires), false) : null;
        $level = match (true) {
            $source === 'none' => 'missing',
            $days === null => 'unknown',
            $days < 0 => 'expired',
            $days <= 30 => 'within_30',
            $days <= 60 => 'within_60',
            $days <= 90 => 'within_90',
            default => 'ok',
        };

        return ['who' => $who !== '' ? $who : 'Name not on file', 'ulid' => $ulid, 'role' => $role, 'state' => $state, 'number' => $number,
            'expires_on' => $expires, 'days' => $days, 'level' => $level, 'on_rightally' => $on, 'source' => $source];
    }

    /** A license number as the state shows it (Texas numbers are seven digits; the records keep them without leading zeros). */
    public static function shown(string $state, string $number): string
    {
        return strtoupper($state) === 'TX' && ctype_digit($number) ? str_pad($number, 7, '0', STR_PAD_LEFT) : $number;
    }

    /** "SMITH, JANE A" (the state's style) as "Jane A Smith". */
    public static function readable(string $name): string
    {
        $parts = array_map('trim', explode(',', $name, 2));
        $full = count($parts) === 2 && $parts[1] !== '' ? $parts[1].' '.$parts[0] : $name;

        return ucwords(strtolower(trim($full)), " -'");
    }
}
