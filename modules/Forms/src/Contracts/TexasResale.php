<?php

declare(strict_types=1);

namespace Modules\Forms\Contracts;

/**
 * CA1 (Dec 2026): the questions for a Texas resale offer on TREC's promulgated forms (owner's decision: TREC forms
 * only), and which TREC addenda the answers call for. The questions only collect the facts the agent and buyer have
 * decided; they never suggest amounts, explain legal effect or write legal wording (TREC rule 537.11).
 *
 * Each question: key, group, ask (plain words), help (one line), type, options, when (only asked if), optional.
 */
final class TexasResale
{
    public const STATE = 'TX';

    public const NAME = 'Buyer contract (TREC)';

    /** Every question can be answered by chat or voice. */
    public const PAGE_ONLY = [];

    public const GROUPS = ['people' => 'People', 'money' => 'Price and money', 'dates' => 'Dates', 'home' => 'The home', 'terms' => 'Special terms'];

    /**
     * @return list<array{key: string, group: string, ask: string, help: string, type: string, options?: array<string, string>, when?: array{0: string, 1: string, 2: mixed}, optional?: bool}>
     */
    public static function questions(): array
    {
        $loan = ['financing', '!=', 'cash'];

        return [
            ['key' => 'property_kind', 'group' => 'home', 'ask' => 'What kind of home is it?', 'help' => 'A condominium uses TREC\'s condominium contract.', 'type' => 'choice',
                'options' => ['house' => 'A house (one to four family)', 'condo' => 'A condominium']],
            ['key' => 'buyers', 'group' => 'people', 'ask' => 'Buyer names, as they will sign', 'help' => 'Everyone who is buying. Separate names with "and".', 'type' => 'text'],
            ['key' => 'sellers', 'group' => 'people', 'ask' => 'Seller names', 'help' => 'As shown on the listing or the tax record. Leave for later if you don\'t know yet.', 'type' => 'text', 'optional' => true],
            ['key' => 'price', 'group' => 'money', 'ask' => 'Offer price', 'help' => 'The price the buyer is offering.', 'type' => 'money'],
            ['key' => 'financing', 'group' => 'money', 'ask' => 'How will the buyer pay?', 'help' => 'Cash, or which kind of loan.', 'type' => 'choice',
                'options' => ['cash' => 'Cash', 'conventional' => 'Conventional loan', 'fha' => 'FHA loan', 'va' => 'VA loan', 'usda' => 'USDA loan', 'other' => 'Another kind of loan']],
            ['key' => 'down_payment', 'group' => 'money', 'ask' => 'Down payment', 'help' => 'What the buyer pays from their own money. The loan amount is worked out from this.', 'type' => 'money', 'when' => $loan],
            ['key' => 'earnest_money', 'group' => 'money', 'ask' => 'Earnest money', 'help' => 'The good-faith deposit the buyer agreed to.', 'type' => 'money'],
            ['key' => 'option_fee', 'group' => 'money', 'ask' => 'Option fee', 'help' => 'What the buyer pays the seller for the right to end the contract during the option days. 0 if none.', 'type' => 'money'],
            ['key' => 'option_days', 'group' => 'money', 'ask' => 'How many option days?', 'help' => 'Days the buyer can end the contract for any reason. 0 if none.', 'type' => 'days'],
            ['key' => 'title_company', 'group' => 'money', 'ask' => 'Title company holding the money', 'help' => 'Its name and office.', 'type' => 'text'],
            ['key' => 'seller_contribution', 'group' => 'money', 'ask' => 'Is the seller paying toward the buyer\'s costs?', 'help' => 'The amount the buyer asked for. 0 if none.', 'type' => 'money'],
            ['key' => 'closing_date', 'group' => 'dates', 'ask' => 'Closing date', 'help' => 'The day the sale closes.', 'type' => 'date'],
            ['key' => 'loan_days', 'group' => 'dates', 'ask' => 'Days for the buyer to get loan approval', 'help' => 'From the date the contract is signed.', 'type' => 'days', 'when' => $loan],
            // QA 28 Dec (#15): the loan limits the Third Party Financing Addendum asks for.
            ['key' => 'loan_years', 'group' => 'money', 'ask' => 'How many years is the loan for?', 'help' => 'The loan term the buyer is applying for, for example 30.', 'type' => 'years', 'when' => $loan],
            ['key' => 'max_rate', 'group' => 'money', 'ask' => 'Highest interest rate the buyer will accept (%)', 'help' => 'From the buyer and their lender, for example 7.25.', 'type' => 'percent', 'when' => $loan],
            ['key' => 'max_origination', 'group' => 'money', 'ask' => 'Highest origination charges the buyer will accept (% of the loan)', 'help' => 'From the buyer\'s Loan Estimate, for example 1.', 'type' => 'percent', 'when' => $loan],
            ['key' => 'possession', 'group' => 'dates', 'ask' => 'When does the buyer move in?', 'help' => 'At closing, or with a short lease before or after.', 'type' => 'choice',
                'options' => ['closing' => 'At closing and funding', 'buyer_lease' => 'Buyer moves in before closing (a lease)', 'seller_lease' => 'Seller stays after closing (a lease)']],
            ['key' => 'offer_expires', 'group' => 'dates', 'ask' => 'When does the offer expire?', 'help' => 'The seller must answer by this day.', 'type' => 'date', 'optional' => true],
            ['key' => 'year_built', 'group' => 'home', 'ask' => 'Year the home was built', 'help' => 'Homes built before 1978 need the lead-based paint addendum.', 'type' => 'year'],
            ['key' => 'hoa', 'group' => 'home', 'ask' => 'Is there a homeowners association (HOA) the owner must join?', 'help' => 'If yes, the HOA addendum is added.', 'type' => 'yesno',
                'when' => ['property_kind', '!=', 'condo']],
            ['key' => 'other_sale', 'group' => 'home', 'ask' => 'Does the buyer need to sell another home first?', 'help' => 'If yes, the addendum for the sale of other property is added.', 'type' => 'yesno'],
            ['key' => 'survey', 'group' => 'home', 'ask' => 'Survey', 'help' => 'Use the seller\'s existing survey, or a new one.', 'type' => 'choice',
                'options' => ['existing' => 'Seller\'s existing survey (with the T-47 affidavit)', 'new_buyer' => 'New survey, buyer pays', 'new_seller' => 'New survey, seller pays']],
            // QA 28 Dec (#14, #32): paragraph 6C's days, and who pays if the existing survey is not accepted.
            ['key' => 'survey_days', 'group' => 'home', 'ask' => 'How many days for the survey?', 'help' => 'Days after the contract is signed to deliver the existing survey and affidavit, or to get the new survey.',
                'type' => 'days', 'when' => ['survey', '!=', '']],
            ['key' => 'survey_fallback', 'group' => 'home', 'ask' => 'If the existing survey is not accepted, who pays for a new one?', 'help' => 'As agreed.', 'type' => 'choice',
                'options' => ['seller' => 'Seller', 'buyer' => 'Buyer'], 'when' => ['survey', '=', 'existing']],
            ['key' => 'title_policy', 'group' => 'home', 'ask' => 'Who pays for the owner\'s title policy?', 'help' => 'As agreed.', 'type' => 'choice', 'options' => ['seller' => 'Seller', 'buyer' => 'Buyer']],
            ['key' => 'disclosure', 'group' => 'home', 'ask' => 'Seller\'s disclosure notice', 'help' => 'Has the buyer received it?', 'type' => 'choice',
                'options' => ['received' => 'Received', 'not_received' => 'Not received yet', 'not_required' => 'Seller is exempt']],
            // QA 28 Dec (#31): paragraph 7B's days when the notice has not been received.
            ['key' => 'disclosure_days', 'group' => 'home', 'ask' => 'Days for the seller to deliver the disclosure notice', 'help' => 'After the contract is signed.', 'type' => 'days',
                'when' => ['disclosure', '=', 'not_received']],
            // QA 28 Dec (#14, #33): paragraph 7D.
            ['key' => 'condition', 'group' => 'home', 'ask' => 'Does the buyer accept the home as it is?', 'help' => 'Or as it is with specific repairs by the seller.', 'type' => 'choice',
                'options' => ['as_is' => 'As it is', 'as_is_repairs' => 'As it is, with specific repairs by the seller']],
            ['key' => 'repairs', 'group' => 'home', 'ask' => 'Which repairs will the seller make?', 'help' => 'List each repair (for example: replace the water heater). Business details only.', 'type' => 'longtext',
                'when' => ['condition', '=', 'as_is_repairs']],
            // QA 28 Dec (#14): paragraph 7I, the seller's water disclosure.
            ['key' => 'water', 'group' => 'home', 'ask' => 'Seller\'s water disclosure', 'help' => 'Has the buyer received it?', 'type' => 'choice',
                'options' => ['received' => 'Received', 'not_received' => 'Not received yet', 'not_required' => 'Seller does not have to give it']],
            ['key' => 'water_days', 'group' => 'home', 'ask' => 'Days for the seller to deliver the water disclosure', 'help' => 'After the contract is signed.', 'type' => 'days',
                'when' => ['water', '=', 'not_received']],
            // QA 28 Dec (#13): what stays goes on the Non-Realty Items Addendum; what the seller takes goes in paragraph 2D.
            ['key' => 'stays', 'group' => 'home', 'ask' => 'Anything extra that stays with the home?', 'help' => 'For example the fridge, washer and dryer. They go on the Non-Realty Items Addendum. Leave empty if nothing.', 'type' => 'text', 'optional' => true],
            ['key' => 'excluded', 'group' => 'home', 'ask' => 'Anything the seller takes that would normally stay?', 'help' => 'For example a chandelier or a mounted TV. It goes in paragraph 2D (exclusions). Leave empty if nothing.', 'type' => 'text', 'optional' => true],
            ['key' => 'warranty', 'group' => 'home', 'ask' => 'Home warranty the seller pays for', 'help' => 'The amount. 0 if none.', 'type' => 'money'],
            ['key' => 'special', 'group' => 'terms', 'ask' => 'Special terms', 'help' => 'Business details only (dates, amounts, who does what). No legal wording: your broker checks this, and ask a lawyer for anything else.', 'type' => 'longtext', 'optional' => true],
        ];
    }

    /**
     * TREC forms the answers call for, in order: [name, keywords to find it in the brokerage's library].
     *
     * @param  array<string, mixed>  $a  answers
     * @return list<array{name: string, why: string, match: list<string>}>
     */
    public static function forms(array $a): array
    {
        $forms = ($a['property_kind'] ?? 'house') === 'condo'
            ? [['name' => 'Residential Condominium Contract (Resale)', 'why' => 'The contract for a condominium.', 'match' => ['condominium contract']]]
            : [['name' => 'One to Four Family Residential Contract (Resale)', 'why' => 'The contract.', 'match' => ['one to four family residential contract (resale)', 'four family residential contract']]];
        if (($a['financing'] ?? null) !== null && $a['financing'] !== 'cash') {
            $forms[] = ['name' => 'Third Party Financing Addendum', 'why' => 'The buyer is getting a loan.', 'match' => ['third party financing']];
        }
        if (($a['hoa'] ?? null) === true && ($a['property_kind'] ?? 'house') !== 'condo') {
            $forms[] = ['name' => 'Addendum for Property Subject to Mandatory Membership in a Property Owners Association', 'why' => 'The home has an HOA.',
                'match' => ['trec 36-', 'addendum for property subject to mandatory membership']]; // not 37-x, the subdivision information form
        }
        if (is_int($a['year_built'] ?? null) && $a['year_built'] < 1978) {
            $forms[] = ['name' => 'Addendum for Seller\'s Disclosure of Information on Lead-Based Paint', 'why' => 'Built before 1978 (required by federal law).',
                'match' => ['lead-based paint', 'lead based paint']];
        }
        if (trim((string) ($a['stays'] ?? '')) !== '') {
            $forms[] = ['name' => 'Non-Realty Items Addendum', 'why' => 'Items that stay with the home (for example the fridge).', 'match' => ['non-realty items', 'non realty items']];
        }
        if (($a['other_sale'] ?? null) === true) {
            $forms[] = ['name' => 'Addendum for Sale of Other Property by Buyer', 'why' => 'The buyer needs to sell another home first.', 'match' => ['sale of other property']];
        }
        if (($a['possession'] ?? null) === 'buyer_lease') {
            $forms[] = ['name' => 'Buyer\'s Temporary Residential Lease', 'why' => 'The buyer moves in before closing.', 'match' => ['buyer\'s temporary', 'buyers temporary', 'buyer temporary']];
        }
        if (($a['possession'] ?? null) === 'seller_lease') {
            $forms[] = ['name' => 'Seller\'s Temporary Residential Lease', 'why' => 'The seller stays after closing.', 'match' => ['seller\'s temporary', 'sellers temporary', 'seller temporary']];
        }

        return $forms;
    }
}
