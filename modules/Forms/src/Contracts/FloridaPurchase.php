<?php

declare(strict_types=1);

namespace Modules\Forms\Contracts;

/**
 * Dec 2026 (owner: Florida after Texas): a Florida buyer's offer on the Florida Realtors/Florida Bar contract the
 * brokerage uploads from its own membership ("AS IS" or the standard Residential contract, or Florida Realtors'
 * newer Contract for Residential Sale and Purchase), with the riders the answers call for. RightAlly never ships
 * these forms: they are Florida Realtors' and The Florida Bar's, licensed to members.
 */
final class FloridaPurchase
{
    public const STATE = 'FL';

    public const NAME = 'Buyer contract (Florida)';

    public const PAGE_ONLY = [];

    public const GROUPS = ['people' => 'People', 'money' => 'Price and money', 'dates' => 'Dates', 'home' => 'The home', 'terms' => 'Special terms'];

    /** @return list<array<string, mixed>> */
    public static function questions(): array
    {
        return PurchaseBasics::with('Escrow agent holding the deposit', [
            'property_kind' => [['key' => 'contract_form', 'group' => 'home', 'ask' => 'Which contract is the buyer using?', 'help' => 'As agreed with the buyer. "AS IS" means the seller makes no repairs; the buyer can still inspect and cancel during the inspection period.',
                'type' => 'choice', 'options' => ['as_is' => '"AS IS" contract', 'standard' => 'Standard contract (seller repairs up to an amount)']]],
            'earnest_money' => [['key' => 'additional_deposit', 'group' => 'money', 'ask' => 'Additional deposit', 'help' => 'A second deposit paid later, if agreed. 0 if none.', 'type' => 'money']],
            'closing_date' => [['key' => 'inspection_days', 'group' => 'dates', 'ask' => 'How many days for inspections?', 'help' => 'The inspection period, from the date the contract is signed.', 'type' => 'days']],
        ]);
    }

    /**
     * @param  array<string, mixed>  $a
     * @return list<array{name: string, why: string, match: list<string>, exclude?: list<string>, optional?: bool}>
     */
    public static function forms(array $a): array
    {
        $forms = [($a['contract_form'] ?? 'as_is') === 'standard'
            ? ['name' => 'Residential Contract For Sale And Purchase (Florida Realtors/Florida Bar)', 'why' => 'The contract (standard, with repairs).',
                'match' => ['residential contract for sale and purchase', 'contract for residential sale and purchase', 'fr/bar residential', 'frbar residential'], 'exclude' => ['as is', 'rider', 'addendum']]
            : ['name' => '"AS IS" Residential Contract For Sale And Purchase (Florida Realtors/Florida Bar)', 'why' => 'The contract ("AS IS").',
                'match' => ['as is residential contract', '"as is" residential contract', 'as-is residential contract', 'fr/bar as is', 'frbar as is'], 'exclude' => ['rider', 'addendum']]];
        if (($a['property_kind'] ?? null) === 'condo') {
            $forms[] = ['name' => 'Condominium rider', 'why' => 'The home is a condominium.', 'match' => ['condominium rider', 'condominium association addendum', 'condominium addendum']];
        }
        // QA 21 Dec (Lakshmi B113): a condominium has the condominium rider, not the HOA disclosure (its HOA question is
        // hidden, so an earlier "yes" for a house no longer counts).
        if (($a['hoa'] ?? null) === true && ($a['property_kind'] ?? 'house') !== 'condo') {
            $forms[] = ['name' => 'Homeowners\' Association/Community Disclosure', 'why' => 'The home has an HOA (Florida law requires the disclosure before the contract is signed).',
                'match' => ['homeowners\' association/community disclosure', 'homeowners association/community disclosure', 'homeowners\' association addendum', 'homeowners association addendum', 'hoa disclosure']];
        }
        if (in_array($a['financing'] ?? null, ['fha', 'va'], true)) {
            $forms[] = ['name' => 'FHA/VA financing rider', 'why' => 'The buyer is getting an FHA or VA loan.', 'match' => ['fha/va', 'va/fha']];
        }
        if (($a['other_sale'] ?? null) === true) {
            $forms[] = ['name' => 'Sale of Buyer\'s Property rider', 'why' => 'The buyer needs to sell another home first.', 'match' => ['sale of buyer\'s property', 'sale of buyers property', 'sale of buyer\'s existing property']];
        }

        return [...$forms, ...PurchaseBasics::leadPaint($a)];
    }
}
