<?php

declare(strict_types=1);

namespace Modules\Forms\Library;

/**
 * QA 18 Dec (Dinakar BUG-029, BUG-030): what each box on TREC's fillable forms is for.
 *
 * TREC's fillable PDFs carry field names copied from an older layout ("to escrow agent within" is the title company,
 * "undefined_5" is the sales price), so reading the name puts answers in the wrong boxes. Each form below is
 * recognised by a few of its field names, and every box the contract assistant fills is listed by its exact name, as
 * checked against the printed page. Footer initials and the address header on each page are found by position.
 *
 * Bindings "contract.…" come from the contract assistant (ContractInterview::fieldValues); a checkbox is ticked when its
 * binding's value is "1". A second buyer's or seller's signature and initials are optional: only used when that person
 * signs.
 */
final class TrecFieldMap
{
    /**
     * Form => [the field names that identify it, the map]. Map entry: name => [type, bind|null, label, role|null].
     */
    private const FORMS = [
        '20-19' => [
            'id' => ['Texas known as', 'Signature8', 'undefined_5'],
            'map' => [
                '1 PARTIES The parties to this contract are' => ['text', 'seller.names', 'Seller names', null],
                'Seller and' => ['text', 'buyer.names', 'Buyer names', null],
                'Addition City of' => ['text', 'deal.city', 'City', null],
                'Texas known as' => ['text', 'deal.address', 'Property address', null],
                'undefined_3' => ['text', 'contract.cash_portion', 'Cash portion of the sales price', null],
                'B Sum of all financing described in the attached' => ['checkbox', 'contract.check.loan', 'Third party financing addendum attached', null],
                'undefined_4' => ['text', 'contract.loan_amount', 'Sum of all financing', null],
                'undefined_5' => ['text', 'contract.sales_price', 'Sales price', null],
                'undefined_6' => ['text', 'contract.title_company', 'Escrow agent', null],
                'as earnest money to' => ['text', 'contract.earnest_money', 'Earnest money', null],
                'as earnest money to 2' => ['text', 'contract.option_fee', 'Option fee', null],
                'the Title Company and Buyers lenders Check one box only' => ['text', 'contract.option_days', 'Option period (days)', null],
                'Sellers_2' => ['checkbox', 'contract.check.title_seller', 'Title policy at seller\'s expense', null],
                'Buyers expense no later' => ['checkbox', 'contract.check.title_buyer', 'Title policy at buyer\'s expense', null],
                'insurance Title Policy issued by' => ['text', 'contract.title_company', 'Title company', null],
                'Buyer' => ['checkbox', 'contract.check.survey_existing', 'Survey: seller\'s existing survey', null],
                'Within three' => ['checkbox', 'contract.check.survey_new_buyer', 'Survey: new survey, buyer pays', null],
                'Within four' => ['checkbox', 'contract.check.survey_new_seller', 'Survey: new survey, seller pays', null],
                '1Within' => ['checkbox', 'contract.check.hoa_yes', 'Property owners association: is subject', null],
                '2 Within' => ['checkbox', 'contract.check.hoa_no', 'Property owners association: is not subject', null],
                '1 Buyer accepts the Property As Is' => ['checkbox', 'contract.check.disclosure_received', 'Seller\'s disclosure notice received', null],
                '2 Buyer accepts the Property As Is provided Seller at Sellers expense shall complete the' => ['checkbox', 'contract.check.disclosure_not_received', 'Seller\'s disclosure notice not received', null],
                'upon' => ['checkbox', 'contract.check.disclosure_exempt', 'Seller not required to give the disclosure notice', null],
                'service contract in an amount not exceeding0' => ['text', 'contract.warranty', 'Residential service contract (up to)', null],
                'A The closing of the sale will be on or before' => ['text', 'contract.closing_month_day', 'Closing date (month and day)', null],
                '20' => ['text', 'contract.closing_year', 'Closing year (last two digits)', null],
                'will' => ['checkbox', 'contract.check.possession_closing', 'Possession upon closing and funding', null],
                'will not be credited to the Sales Price at closing Time is of the' => ['checkbox', 'contract.check.possession_lease', 'Possession under a temporary lease', null],
                'Text3' => ['text', 'contract.special_1', 'Special provisions (line 1)', null],
                'Text3 2' => ['text', 'contract.special_2', 'Special provisions (line 2)', null],
                'Text3 3' => ['text', 'contract.special_3', 'Special provisions (line 3)', null],
                'acknowledged by Seller and Buyers agreement to pay Seller 1' => ['text', 'contract.seller_contribution', 'Seller pays toward buyer\'s expenses (up to)', null],
                // Paragraph 22: the addenda that are part of the contract.
                'Addendum for Reservation of Oil Gas' => ['checkbox', 'contract.check.loan', 'Addenda: Third Party Financing Addendum', null],
                'Sellers Disclos' => ['checkbox', 'contract.check.other_sale', 'Addenda: Sale of Other Property by Buyer', null],
                'Short Sale Addendum' => ['checkbox', 'contract.check.buyer_lease', 'Addenda: Buyer\'s Temporary Residential Lease', null],
                'Addendum for Property Subject to' => ['checkbox', 'contract.check.seller_lease', 'Addenda: Seller\'s Temporary Residential Lease', null],
                'Loan Assumption Addendum_2' => ['checkbox', 'contract.check.lead_paint', 'Addenda: Lead-Based Paint', null],
                'Check Box9' => ['checkbox', 'contract.check.hoa_yes', 'Addenda: Property Owners Association', null],
                'Signature8' => ['signature', null, 'Buyer signature', 'buyer1'],
                'Signature9' => ['signature', null, 'Seller signature', 'seller1'],
                'Signature10' => ['signature', null, 'Second buyer signature', 'buyer2'],
                'Signature11' => ['signature', null, 'Second seller signature', 'seller2'],
                // Broker contact information (page 11): only the side this brokerage acts for is filled.
                'Other Broker Firm' => ['text', 'brokerage.listing_firm', 'Seller\'s broker firm', null],
                'License No_4' => ['text', 'side.seller.agent_name', 'Seller\'s associate name', null],
                'License No_2' => ['text', 'side.seller.agent_email', 'Seller\'s associate email', null],
                'List Assoc Name' => ['text', 'side.seller.agent_phone', 'Seller\'s associate phone', null],
                'Associates Email Address' => ['text', 'brokerage.buyer_firm', 'Buyer\'s broker firm', null],
                'Licensed Supervisor of Associate' => ['text', 'side.buyer.agent_name', 'Buyer\'s associate name', null],
                'License No_6' => ['text', 'side.buyer.agent_email', 'Buyer\'s associate email', null],
                'Other Brokers Address' => ['text', 'side.buyer.agent_phone', 'Buyer\'s associate phone', null],
            ],
        ],
        '40-11' => [
            'id' => ['Street Address and City', '1 Conventional Financing'],
            'map' => [
                'Street Address and City' => ['text', 'deal.address', 'Property address', null],
                'Address of Property' => ['text', 'deal.address', 'Property address', null],
                '1 Conventional Financing' => ['checkbox', 'contract.check.conventional', 'A. Conventional financing', null],
                'a A first mortgage loan in the principal amount of' => ['checkbox', 'contract.check.conventional', 'A(1) First mortgage loan', null],
                'years with interest not to exceed' => ['text', 'contract.loan.conventional', 'First mortgage loan amount', null],
                '3 FHA Insured Financing A Section' => ['checkbox', 'contract.check.fha', 'C. FHA insured financing', null],
                'excluding any financed MIP amortizable monthly for not less' => ['text', 'contract.loan.fha', 'FHA loan amount', null],
                '6 Reverse Mortgage Financing A reverse mortgage loan also known as a Home Equity' => ['checkbox', 'contract.check.va', 'D. VA guaranteed financing', null],
                'excluding_2' => ['text', 'contract.loan.va', 'VA loan amount', null],
                '4 VA Guaranteed Financing A VA guaranteed loan of not less than' => ['checkbox', 'contract.check.usda', 'E. USDA guaranteed financing', null],
                'Charges as shown on Buyers Loan Estimate for the loan not to exceed' => ['text', 'contract.loan.usda', 'USDA loan amount', null],
                '6 Reverse Mortgage Financing A reverse mortgage loan also known as a Home Equity-1' => ['checkbox', 'contract.check.other_loan', 'G. Other financing', null],
                'not to exceed-1' => ['text', 'contract.loan.other', 'Other loan amount', null],
                'Check Box2' => ['checkbox', 'contract.check.buyer_approval', '2A. Subject to Buyer Approval', null],
                'Conversion Mortgage loan in the original principal amount of' => ['text', 'contract.loan_days', 'Days to get Buyer Approval', null],
                'Signature1' => ['signature', null, 'Buyer signature', 'buyer1'],
                'Signature2' => ['signature', null, 'Second buyer signature', 'buyer2'],
                'Signature3' => ['signature', null, 'Seller signature', 'seller1'],
                'Signature4' => ['signature', null, 'Second seller signature', 'seller2'],
            ],
        ],
        '10-6' => [
            'id' => ['Address on or before', 'Signature4'],
            'map' => [
                'Address of Property' => ['text', 'deal.address', 'Property address', null],
                'Address on or before' => ['text', null, 'Address of the buyer\'s other property', null],
                'Signature1' => ['signature', null, 'Buyer signature', 'buyer1'],
                'Signature2' => ['signature', null, 'Seller signature', 'seller1'],
                'Signature3' => ['signature', null, 'Second buyer signature', 'buyer2'],
                'Signature4' => ['signature', null, 'Second seller signature', 'seller2'],
            ],
        ],
    ];

    /**
     * Which TREC form these fields belong to (by its field names), or null.
     *
     * @param  list<array{name: string}>  $raw
     */
    public static function detect(array $raw): ?string
    {
        $names = array_flip(array_map(fn (array $f): string => $f['name'], $raw));
        foreach (self::FORMS as $form => $def) {
            if (array_diff_key(array_flip($def['id']), $names) === []) {
                return $form;
            }
        }

        return null;
    }

    /**
     * What a box on this form is for, or null when it isn't listed (then the general rules apply).
     *
     * @return array{type: string, bind: string|null, label: string, role: string|null}|null
     */
    public static function field(string $form, string $name): ?array
    {
        $e = self::FORMS[$form]['map'][$name] ?? null;

        return $e === null ? null : ['type' => $e[0], 'bind' => $e[1], 'label' => $e[2], 'role' => $e[3]];
    }

    /**
     * The four initials boxes at the foot of a TREC page (buyer, buyer, seller, seller from the left) and the
     * "Contract Concerning (Address of Property)" box at the top of each page, found by where they sit.
     *
     * @param  list<array<string, mixed>>  $fields  mapped fields (top-left origin)
     * @param  array<int|string, mixed>  $sizes
     * @return list<array<string, mixed>>
     */
    public static function byPosition(array $fields, array $sizes): array
    {
        $footer = [];
        foreach ($fields as $i => $f) {
            $height = (float) ($sizes[$f['page'] - 1][1] ?? 792);
            if (($f['type'] ?? '') !== 'text' || ($f['bind'] ?? null) !== null) {
                continue;
            }
            if ($height - 40 < $f['y'] + $f['h'] && $f['w'] < 60) {
                $footer[$f['page']][] = $i;
            } elseif ($f['y'] < 70 && $f['w'] > 250) {
                $fields[$i]['bind'] = 'deal.address';
                $fields[$i]['label'] = 'Property address (page header)';
            }
        }
        foreach ($footer as $idx) {
            if (count($idx) !== 4) {
                continue;
            }
            usort($idx, fn (int $a, int $b): int => $fields[$a]['x'] <=> $fields[$b]['x']);
            foreach (['buyer1', 'buyer2', 'seller1', 'seller2'] as $n => $role) {
                $fields[$idx[$n]] = ['type' => 'initials', 'role' => $role, 'bind' => null, 'optional' => str_ends_with($role, '2'),
                    'label' => (str_starts_with($role, 'buyer') ? 'Buyer' : 'Seller').($role[-1] === '2' ? ' 2' : '').' initials'] + $fields[$idx[$n]];
            }
        }

        return $fields;
    }
}
