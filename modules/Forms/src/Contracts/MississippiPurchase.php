<?php

declare(strict_types=1);

namespace Modules\Forms\Contracts;

/**
 * Dec 2026 (owner: Mississippi buyer offers): an offer on the Mississippi REALTORS "F1 Contract for the Sale and
 * Purchase of Real Estate" the brokerage uploads from its membership, with the Mississippi Real Estate Commission's
 * free forms: Working With a Real Estate Broker (required), and the seller's Property Condition Disclosure Statement
 * (attached when the seller has given it).
 */
final class MississippiPurchase
{
    public const STATE = 'MS';

    public const NAME = 'Buyer contract (Mississippi)';

    public const PAGE_ONLY = [];

    public const GROUPS = ['people' => 'People', 'money' => 'Price and money', 'dates' => 'Dates', 'home' => 'The home', 'terms' => 'Special terms'];

    /** @return list<array<string, mixed>> */
    public static function questions(): array
    {
        return PurchaseBasics::with('Who holds the earnest money?', [
            'closing_date' => [['key' => 'inspection_days', 'group' => 'dates', 'ask' => 'How many days for inspections?', 'help' => 'From the date the contract is signed. 0 if none.', 'type' => 'days']],
        ]);
    }

    /**
     * @param  array<string, mixed>  $a
     * @return list<array{name: string, why: string, match: list<string>, exclude?: list<string>, optional?: bool}>
     */
    public static function forms(array $a): array
    {
        return [
            ['name' => 'Contract for the Sale and Purchase of Real Estate (Mississippi REALTORS F1)', 'why' => 'The contract.',
                'match' => ['contract for the sale and purchase of real estate', 'contract for the purchase and sale of real estate', 'f1 contract'], 'exclude' => ['lots and land', 'addendum', 'listing']],
            ['name' => 'Working With a Real Estate Broker (MREC agency disclosure)', 'why' => 'The Mississippi Real Estate Commission requires it at the first meeting with the buyer.', 'match' => ['working with a real estate broker', 'wwreb']],
            ['name' => 'Property Condition Disclosure Statement (PCDS)', 'why' => 'The seller\'s disclosure, given before the buyer signs an offer. Attach it if the seller has given it.',
                'match' => ['property condition disclosure', 'pcds'], 'optional' => true],
            ...PurchaseBasics::leadPaint($a),
        ];
    }
}
