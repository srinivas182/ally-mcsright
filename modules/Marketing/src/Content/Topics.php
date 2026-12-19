<?php

declare(strict_types=1);

namespace Modules\Marketing\Content;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Support\Connections;
use Modules\Marketing\Highlights;
use stdClass;

/**
 * MK3: what the HQ content desk writes about — questions broker owners and agents search for — and the topic booking
 * that keeps every site unique: a topic and angle booked in a city is not given to any other desk (HQ or tenant) for
 * six months. Cities come from HQ's list for the state, or else by how many listings each city has.
 */
final class Topics
{
    public const BOOKED_DAYS = 180;

    /** key => [landing or article, title pattern, angles] — for broker owners and agents. */
    public const HQ = [
        'brokerage-ops' => ['landing', 'Running a real estate brokerage in {city}, {state}', ['owners', 'growing-teams', 'small-offices']],
        'agent-business' => ['landing', 'For real estate agents in {city}: your whole business in one place', ['new-agents', 'experienced-agents', 'solo-agents']],
        'software-city' => ['landing', 'Brokerage software in {city}, {state}', ['all-in-one', 'switching', 'costs']],
        'open-brokerage' => ['article', 'How to open your own real estate brokerage in {state}', ['licence-steps', 'costs-to-plan', 'first-90-days']],
        'market-for-agents' => ['article', '{city} real estate market: what agents should know', ['prices', 'homes-for-sale', 'days-on-market']],
        'commission-plans' => ['article', 'Commission splits and caps for {city} brokerages', ['splits', 'caps', 'revenue-share']],
        'compliance' => ['article', '{state} rules every real estate broker should know', ['advertising', 'trust-accounts', 'texting-consent']],
        'recruiting' => ['article', 'How {city} brokerages attract and keep agents', ['training', 'tools', 'support']],
        'lead-generation' => ['article', 'Where real estate agents in {city} find new clients', ['website-leads', 'sphere', 'open-houses']],
        'follow-up' => ['article', 'Following up with leads: a plan for {state} agents', ['first-hour', 'long-term', 'texting-rules']],
        'ai-for-agents' => ['article', 'Using AI in a real estate business in {state}', ['writing', 'follow-up', 'what-to-avoid']],
        'agent-websites' => ['article', 'What a {city} agent website needs to bring in clients', ['idx', 'local-pages', 'speed']],
        'referrals' => ['article', 'Agent-to-agent referrals for {state} agents', ['sending', 'receiving', 'tracking']],
        'transaction-management' => ['article', 'Transaction management for {state} brokerages', ['checklists', 'broker-review', 'e-sign']],
        'crm-real-estate' => ['article', 'Choosing a CRM for a {state} real estate team', ['must-haves', 'costs', 'moving-over']],
        'switching-systems' => ['article', 'Moving a {state} brokerage to new software', ['planning', 'data', 'training']],
        'all-in-one' => ['article', 'What an all-in-one platform saves a {state} brokerage', ['money', 'time', 'mistakes']],
        // Owner's request (19 Dec 2026): topics that show what gets a broker's attention, and county pages.
        'recruiting-ready' => ['article', 'Finding agents ready to move in {city}', ['production', 'timing', 'first-call']],
        'contracts' => ['article', 'Writing {state} purchase contracts faster', ['buyer-offers', 'addenda', 'broker-review']],
        'software-county' => ['landing', 'Real estate brokerage software in {county}, {state}', ['all-in-one', 'recruiting', 'contracts']],
    ];

    /** Topics written only for some states (key => state codes): the contract assistant's states. */
    public const ONLY_IN = ['contracts' => Highlights::CONTRACT_STATES];

    /** CT3: HQ's topics by group, for the tick-boxes (key => [group, plain label]). */
    public const HQ_GROUPS = [
        'brokerage-ops' => ['Local pages', 'Running a brokerage in [city]'], 'agent-business' => ['Local pages', 'For agents in [city]'],
        'software-city' => ['Local pages', 'Brokerage software in [city]'],
        'open-brokerage' => ['Running a brokerage', 'Opening a brokerage'], 'commission-plans' => ['Running a brokerage', 'Commission splits, caps and revenue share'],
        'compliance' => ['Running a brokerage', 'Broker rules in [state]'], 'recruiting' => ['Running a brokerage', 'Recruiting and keeping agents'],
        'market-for-agents' => ['Running a brokerage', 'The [city] market for agents'],
        'lead-generation' => ['Agents\' business', 'Getting more leads'], 'follow-up' => ['Agents\' business', 'Following up'],
        'ai-for-agents' => ['Agents\' business', 'Using AI'], 'agent-websites' => ['Agents\' business', 'Building your website'], 'referrals' => ['Agents\' business', 'Working referrals'],
        'transaction-management' => ['Software', 'Transaction management'], 'crm-real-estate' => ['Software', 'CRM for real estate'],
        'switching-systems' => ['Software', 'Switching systems'], 'all-in-one' => ['Software', 'What an all-in-one platform saves'],
        'recruiting-ready' => ['Running a brokerage', 'Finding agents ready to move'], 'contracts' => ['Software', 'Writing contracts faster (TX, FL, IL, MS)'],
        'software-county' => ['Local pages', 'Brokerage software in [county]'],
    ];

    /**
     * MK4: what a brokerage's or agent's blog writes about — for home buyers and sellers in their area. Never topics
     * that rank places by who lives there ("safest", "best schools", "family-friendly"): that is steering under fair
     * housing rules, so it is not on the list at all.
     */
    public const TENANT = [
        'market-update' => ['post', '{city} homes this month: prices, choice and speed', ['buyers', 'sellers', 'investors']],
        'first-time' => ['post', 'Buying your first home in {city}', ['saving-up', 'pre-approval', 'making-an-offer']],
        'selling-prep' => ['post', 'Getting your {city} home ready to sell', ['repairs', 'pricing', 'timing']],
        'downsizing' => ['post', 'Moving to a smaller home in {city}', ['when', 'what-to-keep', 'buying-and-selling']],
        'neighbourhoods' => ['post', 'Places to live around {city}: what each offers', ['commute', 'homes', 'parks-and-shops']],
        'costs' => ['post', 'What buying a home in {city} really costs', ['closing-costs', 'taxes', 'insurance']],
        'relocating' => ['post', 'Moving to {city}: a practical guide', ['first-month', 'renting-or-buying', 'schools-and-services']],
        'down-payment-help' => ['post', 'Down payment help for {city} home buyers', ['programs', 'who-qualifies', 'how-to-apply']],
        'new-construction' => ['post', 'Buying a new-build home in {city}', ['builders', 'upgrades', 'inspections']],
        'va-loans' => ['post', 'Buying in {city} with a VA loan', ['eligibility', 'costs', 'offers']],
        'condos-townhomes' => ['post', 'Condos and townhomes in {city}: what to know', ['hoa-fees', 'rules', 'resale']],
        'pricing' => ['post', 'Pricing your {city} home to sell', ['comparables', 'first-week', 'price-changes']],
        'best-time-to-sell' => ['post', 'When to sell a home in {city}', ['seasons', 'market', 'your-plans']],
        'staging' => ['post', 'Staging a {city} home for sale', ['rooms', 'photos', 'budget']],
        'buy-and-sell' => ['post', 'Selling and buying at the same time in {city}', ['which-first', 'bridge-options', 'timing']],
        'after-the-offer' => ['post', 'After you accept an offer on your {city} home', ['inspection', 'appraisal', 'closing']],
        'price-trends' => ['post', 'How {city} home prices are changing', ['by-area', 'by-type', 'what-it-means']],
        'for-sale-now' => ['post', 'Homes for sale in {city} right now', ['by-price', 'new-this-week', 'price-drops']],
        'rent-vs-buy' => ['post', 'Renting or buying in {city}', ['monthly-costs', 'long-term', 'when-to-buy']],
        'getting-around' => ['post', 'Getting around {city}', ['roads', 'transit', 'commute-times']],
        'parks-and-shops' => ['post', 'Parks, shops and things to do around {city}', ['outdoors', 'shopping', 'weekends']],
        'new-to-state' => ['post', 'New to {state}? Buying your first home here', ['taxes', 'rules', 'what-is-different']],
        'growing-family-space' => ['post', 'Moving to a bigger home in {city}', ['when', 'space-to-look-for', 'selling-first']],
        'buying-together' => ['post', 'Buying a {city} home with family or friends', ['ownership', 'money', 'agreements']],
        'property-tax' => ['post', 'Property tax and the homestead exemption in {city}', ['how-it-works', 'exemptions', 'protests']],
        'home-insurance' => ['post', 'Home insurance for {city} homeowners', ['coverage', 'costs', 'claims']],
        'seasonal-maintenance' => ['post', 'Looking after your {city} home through the year', ['spring', 'summer', 'winter']],
        'renovations' => ['post', 'Renovations that add value in {city}', ['kitchens', 'bathrooms', 'outdoor']],
        'rental-basics' => ['post', 'Buying a rental property in {city}', ['numbers', 'management', 'first-steps']],
        'short-term-rentals' => ['post', 'Short-term rental rules in {city}', ['permits', 'taxes', 'neighbours']],
    ];

    /** CT3: the brokerage topics by group, for the tick-boxes (key => [group, plain label]). */
    public const TENANT_GROUPS = [
        'first-time' => ['Buyers', 'First home'], 'costs' => ['Buyers', 'What buying really costs'], 'down-payment-help' => ['Buyers', 'Down payment help'],
        'new-construction' => ['Buyers', 'New construction'], 'va-loans' => ['Buyers', 'Buying with a VA loan'], 'condos-townhomes' => ['Buyers', 'Condos and townhomes'],
        'selling-prep' => ['Sellers', 'Getting ready to sell'], 'pricing' => ['Sellers', 'Pricing your home'], 'best-time-to-sell' => ['Sellers', 'Best time to sell'],
        'staging' => ['Sellers', 'Staging'], 'buy-and-sell' => ['Sellers', 'Selling and buying at the same time'], 'after-the-offer' => ['Sellers', 'After the offer'],
        'market-update' => ['Market', 'Monthly market update'], 'price-trends' => ['Market', 'Price trends'], 'for-sale-now' => ['Market', 'Homes for sale right now'],
        'rent-vs-buy' => ['Market', 'Renting or buying'],
        'relocating' => ['Moving and living', 'Moving to [city]'], 'neighbourhoods' => ['Moving and living', 'Places to live around [city]'],
        'getting-around' => ['Moving and living', 'Getting around'], 'parks-and-shops' => ['Moving and living', 'Parks and shops'], 'new-to-state' => ['Moving and living', 'New to [state]'],
        'downsizing' => ['Life stages', 'Downsizing'], 'growing-family-space' => ['Life stages', 'Moving to a bigger home'], 'buying-together' => ['Life stages', 'Buying with family or friends'],
        'property-tax' => ['Owners', 'Property tax and homestead exemption'], 'home-insurance' => ['Owners', 'Home insurance'],
        'seasonal-maintenance' => ['Owners', 'Maintenance through the year'], 'renovations' => ['Owners', 'Renovating to add value'],
        'rental-basics' => ['Investors', 'Rental property basics'], 'short-term-rentals' => ['Investors', 'Short-term rental rules'],
    ];

    /**
     * CT3: the topics a desk chose (all when none), the one it used longest ago first, so chosen topics take turns.
     *
     * @param  array<string, array{0: string, 1: string, 2: list<string>}>  $catalog
     * @return array<string, array{0: string, 1: string, 2: list<string>}>
     */
    public static function chosen(stdClass $desk, array $catalog): array
    {
        $inputs = (array) json_decode((string) ($desk->inputs ?? ''), true);
        $picked = array_values(array_intersect(array_map('strval', (array) ($inputs['topics'] ?? [])), array_keys($catalog)));
        $list = $picked === [] ? $catalog : array_intersect_key($catalog, array_flip($picked));
        $last = DB::connection(Connections::control())->table('content_bookings')->where('desk_id', (int) $desk->id)->whereIn('topic', array_keys($list))
            ->groupBy('topic')->selectRaw('topic, max(id) as last')->pluck('last', 'topic')->all();
        $order = array_keys($list);
        usort($order, fn (string $a, string $b): int => [(int) ($last[$a] ?? 0), array_search($a, array_keys($list), true)] <=> [(int) ($last[$b] ?? 0), array_search($b, array_keys($list), true)]);

        return array_merge(...array_map(fn (string $k): array => [$k => $list[$k]], $order));
    }

    public const STATES = ['AL' => 'Alabama', 'AK' => 'Alaska', 'AZ' => 'Arizona', 'AR' => 'Arkansas', 'CA' => 'California', 'CO' => 'Colorado', 'CT' => 'Connecticut',
        'DE' => 'Delaware', 'FL' => 'Florida', 'GA' => 'Georgia', 'HI' => 'Hawaii', 'ID' => 'Idaho', 'IL' => 'Illinois', 'IN' => 'Indiana', 'IA' => 'Iowa', 'KS' => 'Kansas',
        'KY' => 'Kentucky', 'LA' => 'Louisiana', 'ME' => 'Maine', 'MD' => 'Maryland', 'MA' => 'Massachusetts', 'MI' => 'Michigan', 'MN' => 'Minnesota', 'MS' => 'Mississippi',
        'MO' => 'Missouri', 'MT' => 'Montana', 'NE' => 'Nebraska', 'NV' => 'Nevada', 'NH' => 'New Hampshire', 'NJ' => 'New Jersey', 'NM' => 'New Mexico', 'NY' => 'New York',
        'NC' => 'North Carolina', 'ND' => 'North Dakota', 'OH' => 'Ohio', 'OK' => 'Oklahoma', 'OR' => 'Oregon', 'PA' => 'Pennsylvania', 'RI' => 'Rhode Island',
        'SC' => 'South Carolina', 'SD' => 'South Dakota', 'TN' => 'Tennessee', 'TX' => 'Texas', 'UT' => 'Utah', 'VT' => 'Vermont', 'VA' => 'Virginia', 'WA' => 'Washington',
        'WV' => 'West Virginia', 'WI' => 'Wisconsin', 'WY' => 'Wyoming', 'DC' => 'District of Columbia'];

    /**
     * 19 Dec 2026: the desk's counties, by how many listings each has ("Harris County"), for county pages.
     *
     * @return list<string>
     */
    public static function counties(stdClass $desk, int $limit = 40): array
    {
        try {
            $names = DB::connection(Connections::listings())->table('listings')->where('state_or_province', (string) $desk->state)
                ->whereNotNull('county')->where('county', '!=', '')->groupBy('county')->orderByRaw('count(*) desc')->limit($limit)->pluck('county')->all();
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_unique(array_map(fn (mixed $c): string => preg_match('/\b(county|parish|borough)$/i', trim((string) $c)) === 1 ? trim((string) $c)
            : trim((string) $c).((string) $desk->state === 'LA' ? ' Parish' : ' County'), $names)));
    }

    /** @return list<string> the desk's cities, most important first */
    public static function cities(stdClass $desk, int $limit = 40): array
    {
        $own = array_values(array_filter(array_map('strval', (array) json_decode((string) ($desk->cities ?? '[]'), true))));
        if ($own !== []) {
            return array_slice($own, 0, $limit);
        }
        try {
            return array_values(array_map('strval', DB::connection(Connections::listings())->table('listings')->where('state_or_province', (string) $desk->state)
                ->whereNotNull('city')->groupBy('city')->orderByRaw('count(*) desc')->limit($limit)->pluck('city')->all()));
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * The next unbooked topic for this desk (alternating landing pages and articles), booked for six months; null when
     * every topic in every city is taken.
     *
     * @param  array<string, array{0: string, 1: string, 2: list<string>}>  $catalog
     * @return array{city: string, topic: string, angle: string, kind: string, title: string}|null
     */
    public static function next(stdClass $desk, array $catalog, ?string $preferKind = null): ?array
    {
        $db = DB::connection(Connections::control());
        $state = self::STATES[(string) $desk->state] ?? (string) $desk->state;
        $cities = self::cities($desk);
        $cities = $cities === [] ? [$state] : $cities; // no city data yet: state-wide topics
        $counties = self::counties($desk);
        $order = $preferKind === null ? $catalog : array_merge(array_filter($catalog, fn (array $t): bool => $t[0] === $preferKind), $catalog);
        $order = array_filter($order, fn (string $topic): bool => ! isset(self::ONLY_IN[$topic]) || in_array((string) $desk->state, self::ONLY_IN[$topic], true), ARRAY_FILTER_USE_KEY);
        foreach ($cities as $i => $city) {
            foreach ($order as $topic => [$kind, $pattern, $angles]) {
                $byCounty = str_contains($pattern, '{county}');
                if ($byCounty && ! isset($counties[$i])) {
                    continue; // 19 Dec 2026: county pages take turns with the cities, while there are counties left
                }
                $stateWide = ! str_contains($pattern, '{city}') && ! $byCounty;
                foreach ($angles as $angle) {
                    $place = $stateWide ? $state : ($byCounty ? $counties[$i] : $city);
                    $taken = $db->table('content_bookings')->where('state', (string) $desk->state)->where('city', $place)->where('topic', $topic)->where('angle', $angle)
                        ->where('until', '>', now())->exists();
                    if (! $taken) {
                        $db->table('content_bookings')->insert(['state' => (string) $desk->state, 'city' => $place, 'topic' => $topic, 'angle' => $angle, 'desk_id' => $desk->id,
                            'until' => CarbonImmutable::now()->addDays(self::BOOKED_DAYS), 'created_at' => now(), 'updated_at' => now()]);

                        return ['city' => $place, 'topic' => $topic, 'angle' => $angle, 'kind' => $kind,
                            'title' => str_replace(['{city}', '{county}', '{state}'], [$place, $place, $state], $pattern)];
                    }
                }
            }
        }

        return null;
    }

    public static function slug(string $state, string $title, string $angle): string
    {
        return mb_substr(Str::slug($state.' '.$title.' '.$angle), 0, 100);
    }
}
