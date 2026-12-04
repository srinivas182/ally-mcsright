<?php

declare(strict_types=1);

namespace Modules\Billing\Signup;

use Modules\Billing\Catalogue;
use Modules\Billing\Models\AgentPlan;
use Modules\Roster\Verification\ServiceVerifier;

/**
 * B3: how many active licensees the state's records list under a brokerage's license (the agents working under the
 * firm, or under the broker when there is no company), and what the brokerage's share of their RightAlly seats could
 * be each month: from the lowest to the highest seat, at the share for that many paying agents. An estimate: it
 * assumes every one of them joins; shown as such.
 */
final class FirmValue
{
    public function __construct(private readonly Catalogue $catalogue) {}

    /**
     * @param  list<array<string, mixed>>  $licences  the sign-up's (or brokerage's) licenses: state, number, kind
     * @return array{agents: int, state: string, low_cents: int, high_cents: int, percent: string}|null
     */
    public function estimate(array $licences): ?array
    {
        // The company's license first: agents are sponsored by the firm; otherwise by the broker.
        usort($licences, fn (array $a, array $b): int => (($b['kind'] ?? '') === 'company') <=> (($a['kind'] ?? '') === 'company'));
        // The brokerage's own licenses (the designated broker under the company) are not its agents.
        $own = array_map(fn (array $l): string => ServiceVerifier::norm((string) ($l['number'] ?? '')), $licences);
        foreach ($licences as $l) {
            if (! in_array($l['status'] ?? '', ['active', 'test'], true) || ! isset($l['state'], $l['number'])) {
                continue;
            }
            $people = ServiceVerifier::sponsored((string) $l['state'], (string) $l['number']);
            if ($people === null) {
                continue;
            }
            $agents = count(array_filter($people, fn (array $p): bool => ! in_array(ServiceVerifier::norm($p['number']), $own, true)));
            if ($agents === 0) {
                continue;
            }
            $floors = AgentPlan::query()->where('active', true)->pluck('floor_cents')->map(fn ($c): int => (int) $c);
            if ($floors->isEmpty()) {
                return null;
            }
            $percent = $this->catalogue->commissionPercent($agents);

            return ['agents' => $agents, 'state' => (string) $l['state'], 'percent' => $percent,
                'low_cents' => (int) round($agents * (int) $floors->min() * (float) $percent / 100), 'high_cents' => (int) round($agents * (int) $floors->max() * (float) $percent / 100)];
        }

        return null;
    }
}
