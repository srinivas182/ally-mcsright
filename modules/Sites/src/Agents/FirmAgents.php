<?php

declare(strict_types=1);

namespace Modules\Sites\Agents;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Modules\Billing\PaymentSettings;
use Modules\Core\Agents\AgentCredentials;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Tenancy\TenantContext;
use Modules\Roster\Brokerage\BrokerageLicences;
use Modules\Roster\Verification\ServiceVerifier;
use Modules\Sites\AgentSites;
use Modules\Sites\Content\DemoView;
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

    /** @return list<array{slug: string, name: string, first_name: string, number: string, state: string, sample?: bool}> */
    public function all(): array
    {
        // Design previews (the demo website) show the sample agents, so every design's "Our agents" page can be seen.
        $demo = app(DemoView::class);
        if ($demo->active()) {
            return self::samples('TX', []);
        }
        $rules = AgentSites::rules();
        if (! $rules['enabled'] || ! $rules['unjoined'] || ! class_exists(BrokerageLicences::class)) {
            return [];
        }

        // Dec 2026: the brokerage's licences are part of the key, so a license added in Settings › Licenses shows its
        // agents at once (not after the hour).
        return Cache::remember(self::key($this->tenants->id()), 3600, fn (): array => $this->build());
    }

    /** @return array{slug: string, name: string, first_name: string, number: string, state: string, sample?: bool}|null */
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
        Cache::forget(self::key($this->tenants->id()));
    }

    /** "SMITH, ANN MARIE" or "Ann Smith" → "Ann Marie Smith". */
    private static function key(int $tenantId): string
    {
        $licences = array_map(fn (array $l): string => $l['state'].$l['number'].$l['status'], app(BrokerageLicences::class)->all());

        // The payment mode too: a test portal going live stops showing sample agents at once.
        $mode = class_exists(PaymentSettings::class) ? (string) app(PaymentSettings::class)->summary()['mode'] : '';

        // QA 18 Dec (B069): and whether any agent has joined, so the sample agents go the moment one does.
        $agents = self::realAgentLive() ? 'a' : '';

        return 'firm-agents:'.$tenantId.':'.md5(implode('|', $licences).'|'.$mode.'|'.$agents);
    }

    private static function realAgentLive(): bool
    {
        return Site::query()->where('kind', 'agent')->where('status', 'live')->exists();
    }

    public static function displayName(string $full): string
    {
        $full = trim((string) preg_replace('/\s+/', ' ', $full));
        if (str_contains($full, ',')) {
            [$last, $first] = array_map('trim', explode(',', $full, 2));
            $full = trim($first.' '.$last);
        }

        // QA 16 Dec (Lakshmi B036): a name already typed in mixed case ("Priya QA Test") is kept as typed; only
        // ALL CAPS or all lower-case names (as state lists give them) are put in normal case.
        if ($full !== mb_strtoupper($full) && $full !== mb_strtolower($full)) {
            return $full;
        }

        return mb_convert_case(mb_strtolower($full), MB_CASE_TITLE);
    }

    /** @return list<array{slug: string, name: string, first_name: string, number: string, state: string, sample?: bool}> */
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
        // QA 18 Dec (Lakshmi B069): sample agents only until the first real agent's page is live; then visitors see real people only.
        $hasAgents = self::realAgentLive();
        // Owner's request (Dec 2026): a brokerage signed up with a test license sees ten sample agents, so the agent
        // pages can be tried; a real license shows the agents the state lists under it.
        if ($own !== [] && collect($own)->every(fn (array $l): bool => $l['status'] === 'test')) {
            return $hasAgents ? [] : self::samples((string) $own[0]['state'], $taken);
        }
        // Dec 2026 (owner: an older test portal showed no "Our agents"): a brokerage with no license on file while
        // payments are still in test mode is a test portal too, so it gets the sample agents. A live brokerage
        // (payments in live mode) never shows made-up agents.
        if ($own === [] && class_exists(PaymentSettings::class) && app(PaymentSettings::class)->summary()['mode'] === 'test') {
            $state = strtoupper((string) (Site::query()->where('kind', 'brokerage')->value('info->state') ?? 'TX'));

            return $hasAgents ? [] : self::samples(preg_match('/^[A-Z]{2}$/', $state) === 1 ? $state : 'TX', $taken);
        }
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

    /** Made-up agents for a brokerage on a test license (clearly marked: "Sample agent", license SAMPLE-n). */
    public const SAMPLE_NAMES = ['Avery Brooks', 'Jordan Ellis', 'Priya Raman', 'Marcus Webb', 'Elena Torres', 'Daniel Kim', 'Grace Okafor', 'Liam Novak', 'Hannah Price', 'Omar Haddad'];

    /**
     * @param  array<string>  $taken
     * @return list<array{slug: string, name: string, first_name: string, number: string, state: string, sample: bool}>
     */
    private static function samples(string $state, array $taken): array
    {
        $out = [];
        foreach (self::SAMPLE_NAMES as $i => $name) {
            $slug = Str::slug($name);
            if (in_array($slug, $taken, true)) {
                continue;
            }
            $out[] = ['slug' => $slug, 'name' => $name, 'first_name' => (string) strtok($name, ' '), 'number' => 'SAMPLE-'.($i + 1), 'state' => $state, 'sample' => true];
        }

        return $out;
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
