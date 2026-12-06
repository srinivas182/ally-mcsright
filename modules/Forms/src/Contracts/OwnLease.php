<?php

declare(strict_types=1);

namespace Modules\Forms\Contracts;

/**
 * Dec 2026: a residential lease on the brokerage's own form (owner's decision: TREC publishes no standard lease, only
 * temporary ones used with a sale, and Texas REALTORS forms are not used). The assistant asks what the landlord and
 * tenant agreed and fills it; it never suggests rent, deposits or fees.
 */
final class OwnLease
{
    public const NAME = 'Residential lease';

    public const GROUPS = ['people' => 'People', 'money' => 'Rent and money', 'dates' => 'Dates', 'home' => 'The home', 'terms' => 'Special terms'];

    public const PAGE_ONLY = [];

    /** @return list<array<string, mixed>> */
    public static function questions(): array
    {
        return [
            ['key' => 'landlords', 'group' => 'people', 'ask' => 'Landlord names, as they will sign', 'help' => 'The owners, or the company that owns it.', 'type' => 'text'],
            ['key' => 'tenants', 'group' => 'people', 'ask' => 'Tenant names, as they will sign', 'help' => 'Every adult who will sign. Separate names with "and".', 'type' => 'text'],
            ['key' => 'occupants', 'group' => 'people', 'ask' => 'Anyone else who will live there', 'help' => 'Names only. Leave empty if nobody else.', 'type' => 'text', 'optional' => true],
            ['key' => 'rent', 'group' => 'money', 'ask' => 'Monthly rent', 'help' => 'As agreed.', 'type' => 'money'],
            ['key' => 'deposit', 'group' => 'money', 'ask' => 'Security deposit', 'help' => 'As agreed. 0 if none.', 'type' => 'money'],
            ['key' => 'rent_due_day', 'group' => 'money', 'ask' => 'Rent is due on which day of the month?', 'help' => 'A number from 1 to 28.', 'type' => 'days'],
            ['key' => 'start_date', 'group' => 'dates', 'ask' => 'Lease starts on', 'help' => 'The move-in date.', 'type' => 'date'],
            ['key' => 'end_date', 'group' => 'dates', 'ask' => 'Lease ends on', 'help' => 'The last day of the lease.', 'type' => 'date'],
            ['key' => 'year_built', 'group' => 'home', 'ask' => 'Year the home was built', 'help' => 'Homes built before 1978 need the lead-based paint disclosure.', 'type' => 'year'],
            ['key' => 'pets', 'group' => 'home', 'ask' => 'Are pets allowed?', 'help' => 'As the landlord agreed. Assistance animals are not pets.', 'type' => 'yesno'],
            ['key' => 'pet_deposit', 'group' => 'home', 'ask' => 'Pet deposit', 'help' => 'As agreed. 0 if none.', 'type' => 'money', 'when' => ['pets', '==', true]],
            ['key' => 'utilities', 'group' => 'home', 'ask' => 'Who pays the utilities?', 'help' => 'As agreed.', 'type' => 'choice',
                'options' => ['tenant' => 'The tenant pays all', 'landlord' => 'The landlord pays all', 'shared' => 'Shared (say which in special terms)']],
            ['key' => 'special', 'group' => 'terms', 'ask' => 'Special terms', 'help' => 'Business details only. No legal wording: your broker checks this.', 'type' => 'longtext', 'optional' => true],
        ];
    }

    /**
     * @param  array<string, mixed>  $a
     * @return list<array{name: string, why: string, match: list<string>}>
     */
    public static function forms(array $a): array
    {
        $forms = [['name' => 'Your residential lease', 'why' => 'Your brokerage\'s own lease.', 'match' => ['residential lease', 'lease agreement'], 'exclude' => ['temporary', 'addendum']]];
        if (is_int($a['year_built'] ?? null) && $a['year_built'] < 1978) {
            $forms[] = ['name' => 'Lead-based paint disclosure for leases', 'why' => 'Built before 1978 (required by federal law).', 'match' => ['lead-based paint', 'lead based paint'], 'exclude' => ['seller\'s disclosure', 'sellers disclosure']];
        }

        return $forms;
    }
}
