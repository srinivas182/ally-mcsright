<?php

declare(strict_types=1);

namespace Modules\Forms\Contracts;

/**
 * Owner's request (19 Dec 2026): the forms the contract assistant fills for a brokerage's state, which of them the
 * brokerage has, and which are missing, for the "Contract forms" setup step. Texas's TREC forms are added by RightAlly;
 * Florida, Illinois and Mississippi association forms are licensed to members, so each brokerage uploads its own.
 *
 * Every form is listed under the official name the assistant looks for, so uploading it from this list always finds it.
 */
final class ContractForms
{
    /** Answers that call for every form a state's assistant can use (each set once), to list them all. */
    private const CASES = [
        [], ['contract_form' => 'standard'], ['property_kind' => 'condo'], ['hoa' => true], ['financing' => 'conventional'], ['financing' => 'fha'],
        ['other_sale' => true], ['possession' => 'buyer_lease'], ['possession' => 'seller_lease'], ['year_built' => 1970],
    ];

    /**
     * @return array{state: string|null, state_name: string|null, supported: bool, auto: bool, where: string|null, steps: list<string>,
     *     groups: list<array{title: string, forms: list<array{name: string, why: string, needed: bool, template: string|null}>}>, missing: int, ready: bool}
     */
    public static function checklist(?string $state): array
    {
        $state = strtoupper((string) $state);
        $guide = ContractInterview::STATE_GUIDE[$state] ?? null;
        $buyer = ContractInterview::BUYER_SETS[$state] ?? null;
        if ($guide === null || $buyer === null) {
            return ['state' => $state !== '' ? $state : null, 'state_name' => null, 'supported' => false, 'auto' => false, 'where' => null, 'steps' => [],
                'groups' => [], 'missing' => 0, 'ready' => true];
        }
        $groups = [];
        foreach ([['Buyer offers', $buyer, 'buyer'], ['Listings', OwnListing::class, 'listing'], ['Leases', OwnLease::class, 'lease']] as [$title, $set, $kind]) {
            $wanted = [];
            foreach (self::CASES as $i => $answers) {
                foreach ($set::forms($answers) as $n => $f) {
                    // The first form of the base case is the contract itself: needed (a lease only for brokerages that do
                    // leases, so recommended). The rest are used when a deal calls for them.
                    $wanted[$f['name']] ??= $f + ['needed' => $i === 0 && $n === 0 && $kind !== 'lease'];
                }
            }
            foreach (ContractInterview::STATE_FORMS[$state][$kind] ?? [] as $f) {
                $wanted[$f['name']] ??= $f + ['needed' => ! ($f['optional'] ?? false)];
            }
            // Florida's standard contract is needed as well as the "AS IS" one: agents choose per offer.
            if ($state === 'FL' && $kind === 'buyer') {
                foreach ($wanted as $name => $f) {
                    if (str_contains($name, 'Residential Contract For Sale And Purchase')) {
                        $wanted[$name]['needed'] = true;
                    }
                }
            }
            $found = ContractInterview::templatesFor(array_values($wanted));
            $forms = [];
            foreach (array_values($wanted) as $n => $f) {
                $forms[] = ['name' => $f['name'], 'why' => $f['why'], 'needed' => (bool) $f['needed'], 'template' => $found[$n]['template']];
            }
            usort($forms, fn (array $a, array $b): int => [$b['needed'], $a['name']] <=> [$a['needed'], $b['name']]);
            $groups[] = ['title' => $title, 'forms' => $forms];
        }
        $missing = 0;
        foreach ($groups as $g) {
            foreach ($g['forms'] as $f) {
                $missing += $f['needed'] && $f['template'] === null ? 1 : 0;
            }
        }

        return ['state' => $state, 'state_name' => $guide['state'], 'supported' => true, 'auto' => $state === 'TX', 'where' => $guide['where'], 'steps' => $guide['steps'],
            'groups' => $groups, 'missing' => $missing, 'ready' => $missing === 0];
    }
}
