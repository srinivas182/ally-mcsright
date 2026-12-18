<?php

declare(strict_types=1);

namespace Modules\Forms\Contracts;

/**
 * Dec 2026 (owner: Illinois, starting with Chicago): a buyer's offer on the Multi-Board Residential Real Estate
 * Contract (8.0 since February 2025, used by the Chicago Association of REALTORS and the other participating boards),
 * or the board's own purchase contract, uploaded by the brokerage from its membership. Illinois law asks the seller for
 * the Residential Real Property Disclosure Report and the radon disclosure before the contract is signed, so those are
 * attached when the brokerage has them.
 */
final class IllinoisPurchase
{
    public const STATE = 'IL';

    public const NAME = 'Buyer contract (Illinois)';

    public const PAGE_ONLY = [];

    public const GROUPS = ['people' => 'People', 'money' => 'Price and money', 'dates' => 'Dates', 'home' => 'The home', 'terms' => 'Special terms'];

    /** @return list<array<string, mixed>> */
    public static function questions(): array
    {
        return PurchaseBasics::with('Who holds the earnest money?', [
            'earnest_money' => [['key' => 'additional_deposit', 'group' => 'money', 'ask' => 'Additional earnest money', 'help' => 'Paid after attorney review, if agreed. 0 if none.', 'type' => 'money']],
            'closing_date' => [['key' => 'possession_date', 'group' => 'dates', 'ask' => 'When does the buyer get possession?', 'help' => 'Usually the closing date.', 'type' => 'date']],
            'loan_days' => [['key' => 'inspection', 'group' => 'terms', 'ask' => 'Will the buyer have a home inspection?', 'help' => 'If yes, the contract\'s inspection period applies.', 'type' => 'yesno']],
        ], ['warranty']);
    }

    /**
     * @param  array<string, mixed>  $a
     * @return list<array{name: string, why: string, match: list<string>, exclude?: list<string>, optional?: bool}>
     */
    public static function forms(array $a): array
    {
        return [
            ['name' => 'Multi-Board Residential Real Estate Contract (or your board\'s purchase contract)', 'why' => 'The contract.',
                'match' => ['multi-board residential real estate contract', 'multi board residential real estate contract', 'multiboard', 'residential real estate purchase and sale contract'], 'exclude' => ['addendum', 'lease']],
            ['name' => 'Residential Real Property Disclosure Report', 'why' => 'Illinois law: the seller gives it before the contract is signed. Attach it if the seller has given it.',
                'match' => ['residential real property disclosure'], 'optional' => true],
            ['name' => 'Disclosure of Information on Radon Hazards', 'why' => 'Illinois Radon Awareness Act: the seller\'s radon disclosure. Attach it if the seller has given it.',
                'match' => ['radon hazards', 'radon disclosure'], 'optional' => true],
            ...PurchaseBasics::leadPaint($a),
        ];
    }
}
