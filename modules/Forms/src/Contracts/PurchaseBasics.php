<?php

declare(strict_types=1);

namespace Modules\Forms\Contracts;

/**
 * Dec 2026 (owner: Texas, Florida, Mississippi, Illinois/Chicago): the questions every buyer's offer shares, whatever
 * the state's form. Each state's set adds its own few. Like Texas, they only collect facts the agent and buyer decided:
 * never an amount to offer, never legal wording.
 */
final class PurchaseBasics
{
    /** @return array<string, string> */
    public static function groups(): array
    {
        return ['people' => 'People', 'money' => 'Price and money', 'dates' => 'Dates', 'home' => 'The home', 'terms' => 'Special terms'];
    }

    /** @return array<string, array<string, mixed>> keyed by question key, in order */
    public static function questions(string $holder): array
    {
        $loan = ['financing', '!=', 'cash'];
        $list = [
            ['key' => 'property_kind', 'group' => 'home', 'ask' => 'What kind of home is it?', 'help' => 'A condominium needs the condominium rider or paragraph.', 'type' => 'choice',
                'options' => ['house' => 'A house (one to four family)', 'condo' => 'A condominium', 'townhome' => 'A townhome']],
            ['key' => 'buyers', 'group' => 'people', 'ask' => 'Buyer names, as they will sign', 'help' => 'Everyone who is buying. Separate names with "and".', 'type' => 'text'],
            ['key' => 'sellers', 'group' => 'people', 'ask' => 'Seller names', 'help' => 'As shown on the listing or the tax record. Leave for later if you don\'t know yet.', 'type' => 'text', 'optional' => true],
            ['key' => 'price', 'group' => 'money', 'ask' => 'Offer price', 'help' => 'The price the buyer is offering.', 'type' => 'money'],
            ['key' => 'financing', 'group' => 'money', 'ask' => 'How will the buyer pay?', 'help' => 'Cash, or which kind of loan.', 'type' => 'choice',
                'options' => ['cash' => 'Cash', 'conventional' => 'Conventional loan', 'fha' => 'FHA loan', 'va' => 'VA loan', 'usda' => 'USDA loan', 'other' => 'Another kind of loan']],
            ['key' => 'down_payment', 'group' => 'money', 'ask' => 'Down payment', 'help' => 'What the buyer pays from their own money. The loan amount is worked out from this.', 'type' => 'money', 'when' => $loan],
            ['key' => 'earnest_money', 'group' => 'money', 'ask' => 'Earnest money (first deposit)', 'help' => 'The good-faith deposit the buyer agreed to.', 'type' => 'money'],
            ['key' => 'title_company', 'group' => 'money', 'ask' => $holder, 'help' => 'Its name and office.', 'type' => 'text'],
            ['key' => 'seller_contribution', 'group' => 'money', 'ask' => 'Is the seller paying toward the buyer\'s costs?', 'help' => 'The amount the buyer asked for. 0 if none.', 'type' => 'money'],
            ['key' => 'closing_date', 'group' => 'dates', 'ask' => 'Closing date', 'help' => 'The day the sale closes.', 'type' => 'date'],
            ['key' => 'loan_days', 'group' => 'dates', 'ask' => 'Days for the buyer to get loan approval', 'help' => 'From the date the contract is signed.', 'type' => 'days', 'when' => $loan],
            ['key' => 'offer_expires', 'group' => 'dates', 'ask' => 'When does the offer expire?', 'help' => 'The seller must answer by this day.', 'type' => 'date', 'optional' => true],
            ['key' => 'year_built', 'group' => 'home', 'ask' => 'Year the home was built', 'help' => 'Homes built before 1978 need the lead-based paint disclosure.', 'type' => 'year'],
            ['key' => 'hoa', 'group' => 'home', 'ask' => 'Is there a homeowners association (HOA) the owner must join?', 'help' => 'If yes, the HOA disclosure is added.', 'type' => 'yesno',
                'when' => ['property_kind', '!=', 'condo']],
            ['key' => 'other_sale', 'group' => 'home', 'ask' => 'Does the buyer need to sell another home first?', 'help' => 'If yes, the sale of buyer\'s property addendum is added.', 'type' => 'yesno'],
            ['key' => 'stays', 'group' => 'home', 'ask' => 'Anything that stays or goes beyond what the contract lists?', 'help' => 'For example the fridge, washer and dryer. Leave empty if nothing.', 'type' => 'text', 'optional' => true],
            ['key' => 'warranty', 'group' => 'home', 'ask' => 'Home warranty the seller pays for', 'help' => 'The amount. 0 if none.', 'type' => 'money'],
            ['key' => 'special', 'group' => 'terms', 'ask' => 'Special terms', 'help' => 'Business details only (dates, amounts, who does what). No legal wording: your broker checks this, and ask a lawyer for anything else.', 'type' => 'longtext', 'optional' => true],
        ];
        $out = [];
        foreach ($list as $q) {
            $out[$q['key']] = $q;
        }

        return $out;
    }

    /**
     * The basics with a state's own questions put in after the given keys.
     *
     * @param  array<string, list<array<string, mixed>>>  $after  question key => questions to add after it
     * @param  list<string>  $drop
     * @return list<array<string, mixed>>
     */
    public static function with(string $holder, array $after, array $drop = []): array
    {
        $out = [];
        foreach (self::questions($holder) as $key => $q) {
            if (in_array($key, $drop, true)) {
                continue;
            }
            $out[] = $q;
            foreach ($after[$key] ?? [] as $extra) {
                $out[] = $extra;
            }
        }

        return $out;
    }

    /**
     * Federal and common forms every state's buyer offer may need, by the answers.
     *
     * @param  array<string, mixed>  $a
     * @return list<array{name: string, why: string, match: list<string>, exclude?: list<string>, optional?: bool}>
     */
    public static function leadPaint(array $a): array
    {
        return is_int($a['year_built'] ?? null) && $a['year_built'] < 1978
            ? [['name' => 'Lead-based paint disclosure', 'why' => 'Built before 1978 (required by federal law).', 'match' => ['lead-based paint', 'lead based paint']]]
            : [];
    }
}
