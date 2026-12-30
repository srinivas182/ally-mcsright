<?php

declare(strict_types=1);

namespace Modules\Forms\Contracts;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Deals\BuyerAgreementGuard;
use Modules\Core\Support\Connections;
use Modules\Forms\Packets;
use Modules\Forms\Templates;
use Modules\Listings\Models\Listing;
use Modules\Transactions\Models\Deal;
use Throwable;

/**
 * CA1 (Dec 2026): the contract assistant. The agent answers one plain question at a time (typing, tapping a
 * suggestion or, later, speaking); the answers are kept on the deal, read back as a plain summary with anything that
 * looks wrong, and fill the contract forms. It never sends anything: the agent checks the packet, and the broker
 * approves it before it goes to the client.
 *
 * Suggestions come only from facts RightAlly already has (the deal, its people, the MLS listing). It never suggests
 * an amount the buyer should offer or pay.
 */
final class ContractInterview
{
    /**
     * The kinds of deal the assistant writes in each state (owner's order: Texas, Florida, California, Illinois,
     * Mississippi, Alabama). Texas: buyer offers on TREC forms, listings and leases on the brokerage's own forms.
     * Mississippi (Dec 2026, beta broker): listings and leases on the brokerage's own forms, plus the two forms the
     * Mississippi Real Estate Commission publishes (Working With a Real Estate Broker, and the Property Condition
     * Disclosure Statement). Mississippi buyer offers wait for the owner's choice of purchase form.
     */
    public const STATES = ['TX' => ['buyer', 'listing', 'lease'], 'FL' => ['buyer', 'listing', 'lease'], 'IL' => ['buyer', 'listing', 'lease'], 'MS' => ['buyer', 'listing', 'lease']];

    /**
     * Dec 2026 (owner: Texas, Florida, Mississippi, Illinois/Chicago): each state's buyer offer. Texas uses TREC's free
     * forms, added for every Texas brokerage. The others use their Realtor association's forms, which RightAlly never
     * ships: each brokerage uploads its own licensed copies once, guided by STATE_GUIDE.
     */
    public const BUYER_SETS = ['TX' => TexasResale::class, 'FL' => FloridaPurchase::class, 'IL' => IllinoisPurchase::class, 'MS' => MississippiPurchase::class];

    /**
     * Where a brokerage gets each state's forms, shown to the agent and sent to the broker when a form is missing.
     *
     * @var array<string, array{state: string, where: string, steps: list<string>}>
     */
    public const STATE_GUIDE = [
        'TX' => ['state' => 'Texas', 'where' => 'TREC\'s forms are added for you every day. Listing agreements and leases are your brokerage\'s own.',
            'steps' => ['TREC forms: nothing to do. If one is missing, open Forms › Association libraries and connect TREC.', 'Listing agreement or lease: upload your brokerage\'s own once under Forms › Contract forms.']],
        'FL' => ['state' => 'Florida', 'where' => 'Florida Realtors members get the Florida Realtors/Florida Bar forms through their membership (Form Simplicity).',
            'steps' => ['Download the "AS IS" and the standard Residential Contract For Sale And Purchase, and the riders you use (condominium, homeowners\' association, FHA/VA, sale of buyer\'s property).',
                'Upload each once under Forms › Contract forms: each form has its own Upload PDF button and keeps its official name.', 'Open each form and check the boxes RightAlly placed; fix any once for every agent.']],
        'IL' => ['state' => 'Illinois', 'where' => 'Members get the Multi-Board Residential Real Estate Contract (8.0) from their board, for example the Chicago Association of REALTORS.',
            'steps' => ['Download the Multi-Board Residential Real Estate Contract (or your board\'s own purchase contract).',
                'Also keep blank copies of the Residential Real Property Disclosure Report and the Disclosure of Information on Radon Hazards; sellers fill them in.',
                'Upload each once under Forms › Contract forms: each form has its own Upload PDF button and keeps its official name.', 'Open each form and check the boxes RightAlly placed; fix any once for every agent.']],
        'MS' => ['state' => 'Mississippi', 'where' => 'Mississippi REALTORS members get the standard forms (F1 Contract for the Sale and Purchase of Real Estate) through their membership. The Commission\'s forms are free at mrec.ms.gov.',
            'steps' => ['Download the F1 Contract for the Sale and Purchase of Real Estate from Mississippi REALTORS.',
                'Download Working With a Real Estate Broker and the Property Condition Disclosure Statement from mrec.ms.gov.',
                'Upload each once under Forms › Contract forms: each form has its own Upload PDF button and keeps its official name.', 'Open each form and check the boxes RightAlly placed; fix any once for every agent.']],
    ];

    /**
     * Forms a state's commission requires, added to the packet the assistant prepares (matched by name in the
     * brokerage's forms, like the rest).
     *
     * @var array<string, array<string, list<array{name: string, why: string, match: list<string>, optional?: bool}>>>
     */
    public const STATE_FORMS = [
        'FL' => [
            'listing' => [
                ['name' => 'Brokerage relationship disclosure (transaction broker notice)', 'why' => 'Florida law requires the brokerage relationship disclosure before or when the listing agreement is signed. Attach it if you use a separate form.',
                    'match' => ['transaction broker notice', 'brokerage relationship disclosure'], 'optional' => true],
            ],
            'buyer' => [
                ['name' => 'Brokerage relationship disclosure (transaction broker notice)', 'why' => 'Florida law requires it before you show homes or sign an offer. Attach it if you use a separate form.',
                    'match' => ['transaction broker notice', 'brokerage relationship disclosure'], 'optional' => true],
            ],
        ],
        'MS' => [
            'listing' => [
                ['name' => 'Working With a Real Estate Broker (MREC agency disclosure)', 'why' => 'The Mississippi Real Estate Commission requires it before a listing agreement is signed.', 'match' => ['working with a real estate broker', 'wwreb']],
                ['name' => 'Property Condition Disclosure Statement (PCDS)', 'why' => 'Mississippi law requires the seller\'s disclosure for homes of 1 to 4 units sold through a licensee.', 'match' => ['property condition disclosure', 'pcds']],
            ],
            'lease' => [
                ['name' => 'Working With a Real Estate Broker (MREC agency disclosure)', 'why' => 'The Mississippi Real Estate Commission requires it at the first meeting.', 'match' => ['working with a real estate broker', 'wwreb']],
            ],
        ],
    ];

    /**
     * The question sets by kind of deal (Dec 2026): a buyer's offer on TREC forms; a listing agreement and a lease on
     * the brokerage's own forms (TREC publishes neither).
     */
    public const SETS = ['buyer' => TexasResale::class, 'listing' => OwnListing::class, 'lease' => OwnLease::class];

    private const HOLIDAYS = ['01-01', '06-19', '07-04', '11-11', '12-25'];

    public static function supports(Deal $deal): bool
    {
        return isset(self::SETS[$deal->type]) && ($deal->type !== 'buyer' || isset(self::BUYER_SETS[strtoupper((string) $deal->state_code)])) && in_array($deal->type, self::STATES[strtoupper((string) $deal->state_code)] ?? [], true);
    }

    /**
     * The question set for a deal.
     *
     * @return class-string<TexasResale|FloridaPurchase|IllinoisPurchase|MississippiPurchase|OwnListing|OwnLease>
     */
    public static function set(Deal $deal): string
    {
        if ($deal->type === 'buyer') {
            return self::BUYER_SETS[strtoupper((string) $deal->state_code)] ?? TexasResale::class;
        }

        return self::SETS[$deal->type] ?? TexasResale::class;
    }

    /**
     * Where the brokerage gets this state's forms (for the agent's page and the broker's notice).
     *
     * @return array{state: string, where: string, steps: list<string>}|null
     */
    public static function guide(Deal $deal): ?array
    {
        return self::STATE_GUIDE[strtoupper((string) $deal->state_code)] ?? null;
    }

    /**
     * Every question of every set (for the assistant's skills), each key once.
     *
     * @return list<array<string, mixed>>
     */
    public static function allQuestions(): array
    {
        $out = [];
        foreach ([...array_values(self::SETS), ...array_values(self::BUYER_SETS)] as $set) {
            foreach ($set::questions() as $q) {
                $out[$q['key']] ??= $q;
            }
        }

        return array_values($out);
    }

    /**
     * Where the interview stands: each question with its answer and a suggestion, the next one to ask, and whether
     * all are answered (or left for later).
     *
     * @return array{questions: list<array<string, mixed>>, next: string|null, done: bool, groups: array<string, string>, name: string}
     */
    public function state(Deal $deal): array
    {
        $answers = self::answers($deal);
        $later = (array) ($deal->contract_answers['later'] ?? []);
        $suggest = $this->suggestions($deal);
        $out = [];
        $next = null;
        foreach (self::asked($deal, $answers) as $q) {
            $has = array_key_exists($q['key'], $answers);
            $out[] = $q + ['answer' => $answers[$q['key']] ?? null, 'answered' => $has, 'later' => in_array($q['key'], $later, true),
                'suggestion' => $suggest[$q['key']] ?? null];
            if ($next === null && ! $has && ! in_array($q['key'], $later, true)) {
                $next = $q['key'];
            }
        }

        $set = self::set($deal);

        return ['questions' => $out, 'next' => $next, 'done' => $next === null, 'groups' => $set::GROUPS, 'name' => $set::NAME];
    }

    /** Saves one answer (null with $later: "I don't know yet"). */
    public function answer(Deal $deal, string $key, mixed $value, bool $later, User $by): void
    {
        self::guard($deal, $by);
        $q = collect(self::set($deal)::questions())->firstWhere('key', $key) ?? throw ValidationException::withMessages(['key' => 'Unknown question.']);
        $stored = (array) ($deal->contract_answers ?? []);
        $answers = (array) ($stored['answers'] ?? []);
        $laterKeys = array_values(array_diff((array) ($stored['later'] ?? []), [$key]));
        if ($later) {
            unset($answers[$key]);
            $laterKeys[] = $key;
        } else {
            $answers[$key] = self::clean($q, $value);
        }
        $deal->forceFill(['contract_answers' => ['state' => strtoupper((string) $deal->state_code), 'kind' => $deal->type, 'answers' => $answers, 'later' => $laterKeys]])->save();
    }

    /**
     * The plain summary, things that look wrong, and the forms the answers call for (found in the brokerage's library
     * or missing).
     *
     * @return array{lines: list<array{group: string, label: string, value: string, key: string}>, warnings: list<string>, blanks: list<string>, forms: list<array{name: string, why: string, template: string|null, optional: bool}>}
     */
    public function summary(Deal $deal): array
    {
        $a = self::answers($deal);
        $lines = [];
        $blanks = [];
        $set = self::set($deal);
        // QA 18 Dec (Dinakar BUG-028): "I don't know yet" is an answer: the box is left blank to fill in later.
        $later = (array) ($deal->contract_answers['later'] ?? []);
        foreach (self::asked($deal, $a) as $q) {
            if (! array_key_exists($q['key'], $a)) {
                if (! ($q['optional'] ?? false) && ! in_array($q['key'], $later, true)) {
                    $blanks[] = $q['ask'];
                } elseif (in_array($q['key'], $later, true)) {
                    // QA 21 Dec (Lakshmi TX-16): a box left for later shows as open, not as if it wasn't asked.
                    $lines[] = ['group' => $set::GROUPS[$q['group']] ?? '', 'label' => $q['ask'], 'value' => 'Not known yet: fill it in before sending', 'key' => $q['key']];
                }

                continue;
            }
            $lines[] = ['group' => $set::GROUPS[$q['group']] ?? '', 'label' => $q['ask'], 'value' => self::show($q, $a[$q['key']]), 'key' => $q['key']];
        }
        if (isset($a['price'], $a['down_payment']) && ($a['financing'] ?? 'cash') !== 'cash') {
            $loan = (int) $a['price'] - (int) $a['down_payment'];
            $lines[] = ['group' => 'Price and money', 'label' => 'Loan amount (worked out)', 'value' => $loan > 0 ? self::money($loan) : '—', 'key' => 'down_payment'];
        }

        return ['lines' => $lines, 'warnings' => [...self::dealChecks($deal), ...self::warnings($a)], 'blanks' => $blanks, 'forms' => self::templatesFor([...$set::forms($a), ...(self::STATE_FORMS[strtoupper((string) $deal->state_code)][$deal->type] ?? [])])];
    }

    /**
     * Makes the contract packet from the brokerage's TREC forms, filled from the deal and these answers. Nothing is
     * sent; the agent checks it on the packet page.
     */
    public function prepare(Deal $deal, User $by): string
    {
        self::guard($deal, $by);
        $summary = $this->summary($deal);
        if ($summary['blanks'] !== []) {
            throw ValidationException::withMessages(['answers' => 'Answer these first, or choose "I don\'t know yet": '.implode('; ', $summary['blanks']).'.']);
        }
        // QA 30 Dec (B237): an offer that would already have expired is not prepared.
        $expired = array_values(array_filter($summary['warnings'], fn (string $w): bool => $w === 'The offer expiry date is in the past.'));
        if ($expired !== []) {
            throw ValidationException::withMessages(['answers' => 'The offer expiry date is in the past. Change "When does the offer expire?" to a later date first.']);
        }
        $templates = [];
        $missing = [];
        foreach ($summary['forms'] as $f) {
            if ($f['template'] === null) {
                if (! $f['optional']) { // Dec 2026: a seller's disclosure is attached when the brokerage has it
                    $missing[] = $f['name'];
                }
            } else {
                $templates[] = $f['template'];
            }
        }
        if ($missing !== []) {
            throw ValidationException::withMessages(['forms' => 'These forms are not in the brokerage\'s forms yet (your broker adds them once under Forms → Templates): '.implode('; ', $missing).'.']);
        }
        $ulid = app(Packets::class)->create($deal, self::set($deal)::NAME.' for '.$deal->street, $templates, $by);
        // CA3: marked as a contract, so it goes to the broker before the client (when the brokerage has that on).
        DB::connection(Connections::cell())->table('form_packets')->where('ulid', $ulid)->update(['contract' => true]);
        app(AuditLogger::class)->record('forms.contract.prepared', $deal, metadata: ['packet' => $ulid, 'forms' => count($summary['forms'])], label: $deal->street);

        return $ulid;
    }

    /**
     * The answers as values for form fields bound to "contract.…" (dollars and dates written the way forms show them).
     *
     * @return array<string, string>
     */
    public static function fieldValues(Deal $deal): array
    {
        $a = self::answers($deal);
        if ($a === []) {
            return [];
        }
        $out = [];
        foreach (self::set($deal)::questions() as $q) {
            if (array_key_exists($q['key'], $a)) {
                $out['contract.'.$q['key']] = self::form($q, $a[$q['key']]);
            }
        }
        if (isset($a['price'])) {
            $loan = ($a['financing'] ?? 'cash') !== 'cash' && isset($a['down_payment']) ? max(0, (int) $a['price'] - (int) $a['down_payment']) : 0;
            $out['contract.loan_amount'] = $loan > 0 ? number_format($loan / 100, 2) : '';
            $out['contract.cash_portion'] = number_format(((int) $a['price'] - $loan) / 100, 2);
            $out['contract.sales_price'] = number_format((int) $a['price'] / 100, 2);
            // QA 18 Dec (BUG-030): the loan amount in the Third Party Financing Addendum's box for that kind of loan.
            foreach (['conventional', 'fha', 'va', 'usda', 'other'] as $kind) {
                $out['contract.loan.'.$kind] = ($a['financing'] ?? null) === $kind && $loan > 0 ? number_format($loan / 100, 2) : '';
            }
        }

        return $out + self::boxes($a);
    }

    /**
     * QA 18 Dec (BUG-030): the TREC boxes the answers tick ("1" = ticked) and the closing date split the way the
     * resale contract asks for it ("January 29", "27"), and special terms over the form's three lines.
     *
     * @param  array<string, mixed>  $a
     * @return array<string, string>
     */
    private static function boxes(array $a): array
    {
        $tick = fn (bool $on): string => $on ? '1' : '';
        $fin = $a['financing'] ?? null;
        $loan = $fin !== null && $fin !== 'cash';
        $out = ['contract.check.loan' => $tick($loan), 'contract.check.conventional' => $tick($fin === 'conventional'), 'contract.check.fha' => $tick($fin === 'fha'),
            'contract.check.va' => $tick($fin === 'va'), 'contract.check.usda' => $tick($fin === 'usda'), 'contract.check.other_loan' => $tick($fin === 'other'),
            'contract.check.buyer_approval' => $tick($loan && ($a['loan_days'] ?? null) !== null),
            'contract.check.title_seller' => $tick(($a['title_policy'] ?? null) === 'seller'), 'contract.check.title_buyer' => $tick(($a['title_policy'] ?? null) === 'buyer'),
            'contract.check.survey_existing' => $tick(($a['survey'] ?? null) === 'existing'), 'contract.check.survey_new_buyer' => $tick(($a['survey'] ?? null) === 'new_buyer'),
            'contract.check.survey_new_seller' => $tick(($a['survey'] ?? null) === 'new_seller'),
            'contract.check.hoa_yes' => $tick(($a['hoa'] ?? null) === true || ($a['property_kind'] ?? null) === 'condo'), 'contract.check.hoa_no' => $tick(($a['hoa'] ?? null) === false),
            'contract.check.disclosure_received' => $tick(($a['disclosure'] ?? null) === 'received'),
            'contract.check.disclosure_not_received' => $tick(($a['disclosure'] ?? null) === 'not_received'),
            'contract.check.disclosure_exempt' => $tick(($a['disclosure'] ?? null) === 'not_required'),
            'contract.check.possession_closing' => $tick(($a['possession'] ?? null) === 'closing'),
            'contract.check.possession_lease' => $tick(in_array($a['possession'] ?? null, ['buyer_lease', 'seller_lease'], true)),
            'contract.check.buyer_lease' => $tick(($a['possession'] ?? null) === 'buyer_lease'), 'contract.check.seller_lease' => $tick(($a['possession'] ?? null) === 'seller_lease'),
            'contract.check.other_sale' => $tick(($a['other_sale'] ?? null) === true),
            'contract.check.lead_paint' => $tick(isset($a['year_built']) && (int) $a['year_built'] > 0 && (int) $a['year_built'] < 1978),
            // QA 28 Dec (#13, #14, #31–#33): survey payer, As Is, water disclosure, Non-Realty Items Addendum.
            'contract.check.survey_fallback_seller' => $tick(($a['survey'] ?? null) === 'existing' && ($a['survey_fallback'] ?? null) === 'seller'),
            'contract.check.survey_fallback_buyer' => $tick(($a['survey'] ?? null) === 'existing' && ($a['survey_fallback'] ?? null) === 'buyer'),
            'contract.check.as_is' => $tick(($a['condition'] ?? null) === 'as_is'), 'contract.check.as_is_repairs' => $tick(($a['condition'] ?? null) === 'as_is_repairs'),
            'contract.check.water_received' => $tick(($a['water'] ?? null) === 'received'), 'contract.check.water_not_received' => $tick(($a['water'] ?? null) === 'not_received'),
            'contract.check.water_exempt' => $tick(($a['water'] ?? null) === 'not_required'),
            'contract.check.non_realty' => $tick(trim((string) ($a['stays'] ?? '')) !== '')];
        // Paragraph 6C: the survey days go in the line for the survey chosen.
        foreach (['existing' => 'contract.survey_days_existing', 'new_buyer' => 'contract.survey_days_new_buyer', 'new_seller' => 'contract.survey_days_new_seller'] as $kind => $bind) {
            $out[$bind] = ($a['survey'] ?? null) === $kind && isset($a['survey_days']) ? (string) $a['survey_days'] : '';
        }
        // The Third Party Financing Addendum: the loan term, rate and charges in the lines for that kind of loan.
        foreach (['conventional', 'fha', 'va', 'usda', 'other'] as $kind) {
            $on = ($a['financing'] ?? null) === $kind;
            $pct = fn (string $k): string => $on && isset($a[$k]) ? rtrim(rtrim(number_format((float) $a[$k], 3), '0'), '.') : '';
            $out['contract.loan_years.'.$kind] = $on && isset($a['loan_years']) ? (string) $a['loan_years'] : '';
            $out['contract.rate_years.'.$kind] = $out['contract.loan_years.'.$kind];
            $out['contract.max_rate.'.$kind] = $pct('max_rate');
            $out['contract.max_origination.'.$kind] = $pct('max_origination');
        }
        $two = fn (string $text): array => ($l = explode("\n", wordwrap((string) preg_replace('/\s+/', ' ', trim($text)), 70, "\n", true))) !== [''] ? [$l[0], implode(' ', array_slice($l, 1))] : ['', ''];
        [$out['contract.excluded_1'], $out['contract.excluded_2']] = $two((string) ($a['excluded'] ?? ''));
        [$out['contract.repairs_1'], $out['contract.repairs_2']] = ($a['condition'] ?? null) === 'as_is_repairs' ? $two((string) ($a['repairs'] ?? '')) : ['', ''];
        $closing = isset($a['closing_date']) ? CarbonImmutable::parse((string) $a['closing_date']) : null;
        $out['contract.closing_month_day'] = $closing?->format('F j') ?? '';
        $out['contract.closing_year'] = $closing?->format('y') ?? '';
        $special = trim((string) ($a['special'] ?? ''));
        $lines = $special === '' ? [] : explode("\n", wordwrap((string) preg_replace('/\s+/', ' ', $special), 95, "\n", true));
        foreach ([1, 2, 3] as $n) {
            $out['contract.special_'.$n] = $n === 3 ? implode(' ', array_slice($lines, 2)) : ($lines[$n - 1] ?? '');
        }

        return $out;
    }

    /** @return list<string> the "contract.…" bindings form fields can use */
    public static function bindings(): array
    {
        return [...array_map(fn (array $q): string => 'contract.'.$q['key'], self::allQuestions()), 'contract.loan_amount', 'contract.cash_portion', 'contract.sales_price',
            'contract.loan.conventional', 'contract.loan.fha', 'contract.loan.va', 'contract.loan.usda', 'contract.loan.other',
            ...array_keys(self::boxes([]))];
    }

    /** @return array<string, mixed> */
    public static function answers(Deal $deal): array
    {
        return (array) (($deal->contract_answers ?? [])['answers'] ?? []);
    }

    /**
     * Questions that apply given the answers so far (a cash buyer is not asked about the loan).
     *
     * @param  array<string, mixed>  $a
     * @return list<array<string, mixed>>
     */
    private static function asked(Deal $deal, array $a): array
    {
        return array_values(array_filter(self::set($deal)::questions(), function (array $q) use ($a): bool {
            if (! isset($q['when'])) {
                return true;
            }
            [$key, $op, $value] = $q['when'];
            $have = $a[$key] ?? null;
            if ($have === null && $op === '!=' && ($q['ask_early'] ?? false)) {
                return true; // QA 21 Dec (B114): asked before the kind of home is known (the year built on a listing)
            }

            return $have !== null && ($op === '!=' ? $have !== $value : $have === $value);
        }));
    }

    /**
     * Suggestions from what RightAlly already knows: never an amount to offer or pay.
     *
     * @return array<string, mixed>
     */
    private function suggestions(Deal $deal): array
    {
        $db = DB::connection(Connections::cell());
        $people = fn (string $role): string => $db->table('tx_parties')->where('deal_id', $deal->id)->where('role', $role)->orderBy('id')->pluck('name')->implode(' and ');
        $price = $deal->price_cents > 0 ? $deal->price_cents : null;
        $out = array_filter(['buyers' => $people('buyer'), 'sellers' => $people('seller'), 'tenants' => $people('tenant'), 'landlords' => $people('landlord'),
            'price' => $deal->type === 'buyer' ? $price : null, 'list_price' => $deal->type === 'listing' ? $price : null, 'rent' => null,
            'closing_date' => $deal->closing_date?->toDateString()], fn ($v): bool => $v !== null && $v !== '');
        try {
            $listing = $deal->mls_number !== null && $deal->mls_number !== '' ? Listing::query()->where('listing_id', $deal->mls_number)->first() : null;
            if ($listing?->year_built !== null) {
                $out['year_built'] = (int) $listing->year_built;
            }
            if ($listing !== null) {
                $out['property_kind'] = str_contains(mb_strtolower((string) $listing->property_sub_type), 'condo') ? 'condo' : 'house';
            }
        } catch (Throwable) {
            // listings are optional (no MLS connected)
        }

        return $out;
    }

    /** @param array<string, mixed> $q */
    private static function clean(array $q, mixed $v): mixed
    {
        $fail = fn (string $m) => throw ValidationException::withMessages(['value' => $m]);
        $s = is_scalar($v) ? trim((string) $v) : '';

        return match ($q['type']) {
            'money' => ($cents = self::cents($s)) !== null ? $cents : $fail('Type an amount, like 5,000.'),
            // QA 30 Dec (B236): a number that is too big says the most allowed.
            'days' => ctype_digit($s) && (int) $s <= 365 ? (int) $s : $fail(ctype_digit($s) ? 'That is more than a year. Type up to 365 days.' : 'Type a number of days.'),
            'years' => ctype_digit($s) && (int) $s >= 1 && (int) $s <= 40 ? (int) $s : $fail('Type the number of years, like 30.'),
            'percent' => is_numeric(str_replace('%', '', $s)) && (float) str_replace('%', '', $s) > 0 && (float) str_replace('%', '', $s) <= 30
                ? round((float) str_replace('%', '', $s), 3) : $fail('Type a percent, like 7.25.'),
            'year' => ctype_digit($s) && (int) $s >= 1700 && (int) $s <= (int) date('Y') + 2 ? (int) $s : $fail('Type the year, like 1985.'),
            'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) === 1 && strtotime($s) !== false ? $s : $fail('Choose a date.'),
            'yesno' => in_array($v, [true, false, 'yes', 'no', 1, 0, '1', '0'], true) ? in_array($v, [true, 'yes', 1, '1'], true) : $fail('Choose yes or no.'),
            'choice' => isset($q['options'][$s]) ? $s : $fail('Choose one of the answers.'),
            'longtext' => mb_substr(strip_tags($s), 0, 2000),
            default => $s !== '' || ($q['optional'] ?? false) ? mb_substr(strip_tags($s), 0, 300) : $fail('Type an answer, or choose "I don\'t know yet".'),
        };
    }

    /** "$5,000", "5000", "5,000.50" → cents. */
    private static function cents(string $s): ?int
    {
        $s = str_replace([',', '$', ' '], '', $s);

        return preg_match('/^\d{1,10}(\.\d{1,2})?$/', $s) === 1 ? (int) round((float) $s * 100) : null;
    }

    /**
     * An answer in plain words (for read-backs and counter-offers).
     *
     * @param  array<string, mixed>  $q
     */
    public static function shown(array $q, mixed $v): string
    {
        return self::show($q, $v);
    }

    /** @param array<string, mixed> $q */
    private static function show(array $q, mixed $v): string
    {
        return match ($q['type']) {
            'money' => self::money((int) $v),
            'days' => $v.' days',
            'percent' => rtrim(rtrim(number_format((float) $v, 3), '0'), '.').'%',
            'years' => $v.' years',
            'date' => CarbonImmutable::parse((string) $v)->format('D, M j, Y'),
            'yesno' => $v ? 'Yes' : 'No',
            'choice' => (string) ($q['options'][$v] ?? $v),
            default => (string) $v !== '' ? (string) $v : '—',
        };
    }

    /** @param array<string, mixed> $q */
    private static function form(array $q, mixed $v): string
    {
        return match ($q['type']) {
            'money' => number_format((int) $v / 100, 2),
            'percent' => rtrim(rtrim(number_format((float) $v, 3), '0'), '.'),
            'date' => CarbonImmutable::parse((string) $v)->format('m/d/Y'),
            'yesno' => $v ? 'Yes' : 'No',
            'choice' => (string) ($q['options'][$v] ?? $v),
            default => (string) $v,
        };
    }

    private static function money(int $cents): string
    {
        return '$'.number_format($cents / 100, $cents % 100 === 0 ? 0 : 2);
    }

    /**
     * @param  array<string, mixed>  $a
     * @return list<string>
     */
    private static function warnings(array $a): array
    {
        $w = [];
        $today = CarbonImmutable::today();
        foreach (['closing_date' => 'The closing date', 'offer_expires' => 'The offer expiry date'] as $key => $label) {
            if (! isset($a[$key])) {
                continue;
            }
            $d = CarbonImmutable::parse((string) $a[$key]);
            if ($d->lessThan($today)) {
                $w[] = $label.' is in the past.';
            } elseif ($d->isWeekend()) {
                $w[] = $label.' is a '.$d->format('l').'. Title companies usually close on weekdays.';
            } elseif (in_array($d->format('m-d'), self::HOLIDAYS, true)) {
                $w[] = $label.' is a public holiday.';
            }
        }
        if (isset($a['start_date'], $a['end_date']) && $a['end_date'] <= $a['start_date']) {
            $w[] = 'The end date is not after the start date.';
        }
        if (isset($a['start_date']) && CarbonImmutable::parse((string) $a['start_date'])->lessThan($today)) {
            $w[] = 'The start date is in the past.';
        }
        if (isset($a['rent_due_day']) && ((int) $a['rent_due_day'] < 1 || (int) $a['rent_due_day'] > 28)) {
            $w[] = 'Rent should be due on a day from 1 to 28, so every month has it.';
        }
        if (isset($a['closing_date'], $a['offer_expires']) && $a['offer_expires'] > $a['closing_date']) {
            $w[] = 'The offer expires after the closing date.';
        }
        if (isset($a['price'], $a['down_payment']) && ($a['financing'] ?? 'cash') !== 'cash' && (int) $a['down_payment'] >= (int) $a['price']) {
            $w[] = 'The down payment is the whole price or more: check the loan answers.';
        }
        if (isset($a['option_days'], $a['option_fee']) && (int) $a['option_days'] > 0 && (int) $a['option_fee'] === 0) {
            $w[] = 'There are option days but no option fee.';
        }
        if (isset($a['earnest_money'], $a['price']) && (int) $a['earnest_money'] > (int) $a['price']) {
            $w[] = 'The earnest money is more than the price.';
        }
        if (isset($a['seller_contribution'], $a['price']) && (int) $a['seller_contribution'] >= (int) $a['price']) {
            $w[] = 'The seller\'s contribution is the whole price or more.';
        }

        return $w;
    }

    /**
     * CA3: checks about the deal itself, before writing: a signed buyer agreement (Texas buyer deals; Texas law since Jan 1, 2026), the
     * brokerage on both sides, and the home's MLS status.
     *
     * @return list<string>
     */
    private static function dealChecks(Deal $deal): array
    {
        $w = [];
        $db = DB::connection(Connections::cell());
        $texas = strtoupper((string) $deal->state_code) === 'TX';
        $agreement = $deal->type !== 'buyer' ? true : $db->table('form_packets')->join('form_packet_forms', 'form_packet_forms.packet_id', '=', 'form_packets.id')
            ->join('form_templates', 'form_templates.id', '=', 'form_packet_forms.template_id')
            ->where('form_packets.deal_id', $deal->id)->where('form_packets.status', 'completed')
            ->where(fn ($q) => $q->where('form_templates.name', 'like', '%buyer%representation%')->orWhere('form_templates.name', 'like', '%buyer%agreement%'))->exists();
        // Also signed and recorded at the buyer consultation (Appointments) for this deal's client.
        $agreement = $agreement || ($deal->contact_id !== null && app(BuyerAgreementGuard::class)->hasSigned((int) $deal->contact_id));
        if (! $agreement) {
            $w[] = $texas ? 'No signed buyer representation agreement is on this deal. Texas law requires a written agreement before you work with a buyer.'
                : 'No signed buyer agreement is on this deal. MLS rules (since August 2024) require a written agreement with the buyer before you show homes.';
        }
        if ($deal->paired_deal_id !== null) {
            $w[] = match (strtoupper((string) $deal->state_code)) {
                'TX' => 'Your brokerage is on both sides of this sale: add the intermediary consent and tell your broker.',
                'FL' => 'Your brokerage is on both sides of this sale: in Florida you work as a transaction broker for both. Check the brokerage relationship disclosure with your broker.',
                'IL' => 'Your brokerage is on both sides of this sale: Illinois requires both clients\' written consent to dual agency. Tell your broker.',
                default => 'Your brokerage is on both sides of this sale: both clients must sign the dual agency consent (on the Working With a Real Estate Broker form). Tell your broker.',
            };
        }
        try {
            $status = $deal->mls_number !== null && $deal->mls_number !== '' ? Listing::query()->where('listing_id', $deal->mls_number)->value('standard_status') : null;
            if (is_string($status) && ! in_array($status, ['Active', 'Coming Soon'], true)) {
                $w[] = 'The MLS shows this home as "'.$status.'". Check it is still for sale.';
            }
        } catch (Throwable) {
            // listings are optional
        }

        return $w;
    }

    /**
     * The forms the answers call for, each matched to an active template in the brokerage's library by its name.
     *
     * @param  list<array{name: string, why: string, match: list<string>, exclude?: list<string>, optional?: bool}>  $wanted
     * @return list<array{name: string, why: string, template: string|null, optional: bool}>
     */
    public static function templatesFor(array $wanted): array
    {
        $templates = DB::connection(Connections::cell())->table('form_templates')->where('active', true)->orderByDesc('id')->get(['ulid', 'name']);
        $out = [];
        foreach ($wanted as $f) {
            $hit = $templates->first(function (object $t) use ($f): bool {
                $name = mb_strtolower(str_replace('’', "'", (string) $t->name));
                foreach ($f['exclude'] ?? [] as $x) {
                    if (str_contains($name, $x)) {
                        return false;
                    }
                }
                foreach ($f['match'] as $m) {
                    if (str_contains($name, $m)) {
                        return true;
                    }
                }

                return false;
            });
            $out[] = ['name' => $f['name'], 'why' => $f['why'], 'template' => $hit !== null ? (string) $hit->ulid : null, 'optional' => (bool) ($f['optional'] ?? false)];
        }

        return $out;
    }

    private static function guard(Deal $deal, User $by): void
    {
        if (! (Templates::manages($by) || $deal->agent_user_id === $by->id || $deal->agent_user_id === $by->assisted_user_id)) {
            throw ValidationException::withMessages(['deal' => 'Only the deal\'s agent (or the office) can write its contract.']);
        }
        if (! self::supports($deal)) {
            throw ValidationException::withMessages(['deal' => 'The contract assistant writes buyer offers, listing agreements and leases in Texas, Florida, Illinois and Mississippi, for now.']);
        }
    }
}
