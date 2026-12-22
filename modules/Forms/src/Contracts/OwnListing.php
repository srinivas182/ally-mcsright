<?php

declare(strict_types=1);

namespace Modules\Forms\Contracts;

/**
 * Dec 2026: a listing agreement on the brokerage's own form (owner's decision: TREC publishes no listing agreement,
 * and Texas REALTORS forms are not used). The brokerage adds its own listing agreement once; the assistant asks
 * these questions and fills it. The brokerage's fee is typed by the agent on the page only, never by the assistant.
 */
final class OwnListing
{
    public const NAME = 'Listing agreement';

    public const GROUPS = ['people' => 'People', 'home' => 'The home', 'money' => 'Price and fee', 'dates' => 'Dates', 'terms' => 'Special terms'];

    /** Asked on the page only, never by chat or voice: the brokerage's fee. */
    public const PAGE_ONLY = ['fee'];

    /** @return list<array<string, mixed>> */
    public static function questions(): array
    {
        return [
            ['key' => 'sellers', 'group' => 'people', 'ask' => 'Seller names, as they will sign', 'help' => 'Everyone on the title. Separate names with "and".', 'type' => 'text'],
            ['key' => 'property_kind', 'group' => 'home', 'ask' => 'What kind of home is it?', 'help' => 'As it will be listed.', 'type' => 'choice',
                'options' => ['house' => 'A house (one to four family)', 'condo' => 'A condominium', 'land' => 'Land or lot', 'other' => 'Something else']],
            ['key' => 'year_built', 'group' => 'home', 'ask' => 'Year the home was built', 'help' => 'Homes built before 1978 need the lead-based paint disclosure.', 'type' => 'year',
                'when' => ['property_kind', '!=', 'land'], 'ask_early' => true],
            ['key' => 'hoa', 'group' => 'home', 'ask' => 'Is there a homeowners association (HOA)?', 'help' => 'Buyers will need its documents.', 'type' => 'yesno'],
            ['key' => 'list_price', 'group' => 'money', 'ask' => 'List price', 'help' => 'The price the seller chose.', 'type' => 'money'],
            ['key' => 'fee', 'group' => 'money', 'ask' => 'Your brokerage\'s fee, as agreed with the seller', 'help' => 'As on your brokerage\'s fee schedule (a percent like 3%, or an amount). Type it yourself: the assistant never fills this.', 'type' => 'text'],
            ['key' => 'start_date', 'group' => 'dates', 'ask' => 'Listing starts on', 'help' => 'The first day of the agreement.', 'type' => 'date'],
            ['key' => 'end_date', 'group' => 'dates', 'ask' => 'Listing ends on', 'help' => 'The last day of the agreement.', 'type' => 'date'],
            ['key' => 'mls', 'group' => 'terms', 'ask' => 'Will it be on the MLS?', 'help' => 'If not, the seller signs your MLS opt-out form too.', 'type' => 'yesno'],
            ['key' => 'lockbox', 'group' => 'terms', 'ask' => 'May you use a lockbox?', 'help' => 'As the seller agreed.', 'type' => 'yesno'],
            ['key' => 'special', 'group' => 'terms', 'ask' => 'Special terms', 'help' => 'Business details only. No legal wording: your broker checks this.', 'type' => 'longtext', 'optional' => true],
        ];
    }

    /**
     * @param  array<string, mixed>  $a
     * @return list<array{name: string, why: string, match: list<string>}>
     */
    public static function forms(array $a): array
    {
        $forms = [['name' => 'Your listing agreement', 'why' => 'Your brokerage\'s own listing agreement.', 'match' => ['listing agreement', 'right to sell', 'listing contract'], 'exclude' => ['addendum', 'amendment']]];
        if (is_int($a['year_built'] ?? null) && $a['year_built'] < 1978) {
            $forms[] = ['name' => 'Addendum for Seller\'s Disclosure of Information on Lead-Based Paint', 'why' => 'Built before 1978 (required by federal law).',
                'match' => ['lead-based paint', 'lead based paint']];
        }

        return $forms;
    }
}
