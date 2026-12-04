<?php

declare(strict_types=1);

namespace Modules\Sites\Agents;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Modules\Core\Agents\AgentCredentials;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Tenancy\TenantContext;
use Modules\Roster\Brokerage\BrokerageLicences;
use Modules\Roster\Verification\ServiceVerifier;
use Modules\Sites\AgentSites;
use Modules\Sites\Models\Site;

/**
 * B3 (broker feedback, Dec 2026): the agents the state's records list under the brokerage (sponsored by its company
 * or broker license) who are not on RightAlly yet. Each gets a professional page on the brokerage's website by
 * default, built from the public record and the brokerage's details; enquiries go to the broker until the agent joins
 * and chooses a seat. The broker can switch these pages off (Website › Agents: "Show agents who haven't joined yet").
 * They come and go with the state's records: an agent who moves to another firm disappears here the next day.
 */
final class FirmAgents
{
    public function __construct(private readonly TenantContext $tenants) {}

    /** @return list<array{slug: string, name: string, first_name: string, number: string, state: string}> */
    public function all(): array
    {
        $rules = AgentSites::rules();
        if (! $rules['enabled'] || ! $rules['unjoined'] || ! class_exists(BrokerageLicences::class)) {
            return [];
        }

        return Cache::remember('firm-agents:'.$this->tenants->id(), 3600, fn (): array => $this->build());
    }

    /** @return array{slug: string, name: string, first_name: string, number: string, state: string}|null */
    public function find(string $slug): ?array
    {
        foreach ($this->all() as $a) {
            if ($a['slug'] === $slug) {
                return $a;
            }
        }

        return null;
    }

    public function forget(): void
    {
        Cache::forget('firm-agents:'.$this->tenants->id());
    }

    /** "SMITH, ANN MARIE" or "Ann Smith" → "Ann Marie Smith". */
    public static function displayName(string $full): string
    {
        $full = trim((string) preg_replace('/\s+/', ' ', $full));
        if (str_contains($full, ',')) {
            [$last, $first] = array_map('trim', explode(',', $full, 2));
            $full = trim($first.' '.$last);
        }

        return mb_convert_case(mb_strtolower($full), MB_CASE_TITLE);
    }

    /** @return list<array{slug: string, name: string, first_name: string, number: string, state: string}> */
    private function build(): array
    {
        $own = app(BrokerageLicences::class)->all();
        $ownNumbers = array_map(fn (array $l): string => ServiceVerifier::norm($l['number']), $own);
        // Agents already on RightAlly (by license number, or by name) have their own pages.
        $credentials = app(AgentCredentials::class);
        $joinedNumbers = [];
        $joinedNames = [];
        foreach (User::query()->whereIn('kind', [UserKind::Agent, UserKind::Owner])->get() as $u) {
            $lic = $credentials->licence($u->id);
            if ($lic !== null) {
                $joinedNumbers[] = ServiceVerifier::norm($lic['number']);
            }
            $joinedNames[] = mb_strtolower(trim($u->first_name.' '.$u->last_name));
        }
        $taken = Site::query()->where('kind', 'agent')->pluck('slug')->map(fn ($s): string => (string) $s)->all();
        $out = [];
        foreach ($own as $l) {
            if (! $l['good']) {
                continue;
            }
            foreach (ServiceVerifier::sponsored($l['state'], $l['number']) ?? [] as $p) {
                $n = ServiceVerifier::norm($p['number']);
                $name = self::displayName($p['name']);
                if ($name === '' || in_array($n, $ownNumbers, true) || in_array($n, $joinedNumbers, true) || in_array(mb_strtolower($name), $joinedNames, true) || isset($out[$n])) {
                    continue;
                }
                $slug = Str::slug($name);
                if ($slug === '' || in_array($slug, $taken, true)) {
                    $slug = trim($slug.'-'.substr($n, -4), '-');
                }
                $taken[] = $slug;
                $out[$n] = ['slug' => $slug, 'name' => $name, 'first_name' => (string) strtok($name, ' '), 'number' => self::shown($l['state'], $p['number']), 'state' => $l['state']];
            }
        }
        $list = array_values($out);
        usort($list, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $list;
    }

    /**
     * A license number as the state writes it. The records keep numbers without leading zeros (so "0700001" and
     * "700001" match); Texas numbers are written with seven digits.
     */
    public static function shown(string $state, string $number): string
    {
        return strtoupper($state) === 'TX' && ctype_digit($number) ? str_pad($number, 7, '0', STR_PAD_LEFT) : $number;
    }
}
