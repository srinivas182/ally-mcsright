<?php

declare(strict_types=1);

namespace Modules\Forms\Library;

/**
 * Turns fillable PDF fields into RightAlly form fields: type (text, date, checkbox, signature, initials, date
 * signed), who signs (seller, buyer, either agent), and what auto-fills it (address, price, names, dates…), from
 * the field's name ("Seller1Signature", "property_address", "List Price"). Anything it cannot place with
 * confidence is left for review: signature fields with no recognisable signer get the role "unassigned", which
 * stops the packet being sent until someone assigns it in the visual editor.
 */
final class FieldMapper
{
    public const UNASSIGNED = 'unassigned';

    /** Phrase in the field name => binding. First match wins, so more specific phrases come first. */
    /** @var array<string, string|null> */
    private const BINDINGS = [
        'seller name' => 'seller.names', 'sellers name' => 'seller.names', 'owner name' => 'seller.names', 'seller 1 name' => 'seller.1.name', 'seller 2 name' => 'seller.2.name',
        'buyer name' => 'buyer.names', 'buyers name' => 'buyer.names', 'purchaser name' => 'buyer.names', 'buyer 1 name' => 'buyer.1.name', 'buyer 2 name' => 'buyer.2.name',
        'agent email' => 'agent.email', 'licensee email' => 'agent.email', 'agent phone' => 'agent.phone', 'licensee phone' => 'agent.phone',
        'agent name' => 'agent.name', 'licensee name' => 'agent.name', 'listing agent' => 'agent.name',
        // QA 16 Dec (Lakshmi B018): each side's firm separately; the brokerage only fills the side it acts for.
        'listing broker firm' => 'brokerage.listing_firm', 'listing brokers firm' => 'brokerage.listing_firm', 'other broker firm' => 'brokerage.buyer_firm', 'other brokers firm' => 'brokerage.buyer_firm',
        'brokerage' => 'brokerage.name', 'broker firm' => 'brokerage.name', 'firm name' => 'brokerage.name', 'broker name' => 'brokerage.name',
        'closing date' => 'deal.closing_date', 'close of escrow' => 'deal.closing_date', 'effective date' => 'deal.contract_date', 'contract date' => 'deal.contract_date',
        'street address and city' => 'deal.address', 'address of property' => 'deal.address', // TREC's addenda
        'mls' => 'deal.mls', 'zip' => 'deal.postal_code', 'postal' => 'deal.postal_code', 'city' => 'deal.city',
        'property address' => 'deal.address', 'street address' => 'deal.address', 'address' => 'deal.address',
        // CA1: what the contract assistant asks, for TREC forms' fields (matched before the general "price").
        'additional earnest money' => null,
        // Dec 2026 (Florida, Illinois, Mississippi offers on the brokerage's uploaded association forms).
        'additional deposit' => 'contract.additional_deposit', 'inspection period' => 'contract.inspection_days', 'possession date' => 'contract.possession_date',
        'earnest money' => 'contract.earnest_money', 'option fee' => 'contract.option_fee', 'title company' => 'contract.title_company', 'escrow agent' => 'contract.title_company',
        'cash portion' => 'contract.cash_portion', 'sum of all financing' => 'contract.loan_amount', 'loan amount' => 'contract.loan_amount',
        'list price' => 'deal.price', 'sales price' => 'deal.price', 'purchase price' => 'deal.price', 'price' => 'deal.price',
    ];

    /**
     * @param  list<array{name: string, type: string, page: int, rect: array{0: float, 1: float, 2: float, 3: float}}>  $raw
     * @param  array<int|string, mixed>  $sizes  [[width, height], ...] in points
     * @param  bool  $buyerLeft  the form signs buyers on the left and sellers on the right (TREC's forms)
     * @return list<array<string, mixed>>
     */
    public static function map(array $raw, array $sizes, bool $buyerLeft = false): array
    {
        $fields = [];
        $keys = [];
        // QA 18 Dec (Dinakar BUG-029, BUG-030): TREC's own forms are mapped box by box, not by their (misleading) names.
        $trec = TrecFieldMap::detect($raw);
        foreach ($raw as $f) {
            $size = $sizes[$f['page'] - 1] ?? null;
            if (! is_array($size)) {
                continue;
            }
            [$x1, $y1, $x2, $y2] = $f['rect'];
            $w = $x2 - $x1;
            $h = $y2 - $y1;
            $y = (float) $size[1] - $y2; // PDF origin is bottom-left; ours is top-left
            if ($w < 2 || $h < 2 || $x1 < 0 || $y < 0 || $x2 > (float) $size[0] + 0.5 || $y2 > (float) $size[1] + 0.5) {
                continue;
            }
            $words = self::words($f['name']);
            $role = self::role($words);
            $type = match (true) {
                $f['type'] === 'signature' || preg_match('/\b(signature|sign here|signed by)\b/', $words) === 1 && ! str_contains($words, 'date') => 'signature',
                preg_match('/\binitials?\b/', $words) === 1 => 'initials',
                preg_match('/\bdate\b/', $words) === 1 && preg_match('/\b(sign|signed|signature)\b/', $words) === 1 => 'date_signed',
                $f['type'] === 'checkbox' => 'checkbox',
                preg_match('/\bdate\b/', $words) === 1 => 'date',
                default => 'text',
            };
            $signer = in_array($type, ['signature', 'initials', 'date_signed'], true);
            $base = substr(trim((string) preg_replace('/[^a-z0-9]+/', '_', $words), '_'), 0, 34);
            $base = preg_match('/^[a-z]/', $base) === 1 ? $base : 'f_'.$base;
            $key = $base;
            for ($n = 2; isset($keys[$key]); $n++) {
                $key = $base.'_'.$n;
            }
            $keys[$key] = true;
            $field = ['key' => $key, 'type' => $type, 'page' => $f['page'], 'x' => round($x1, 1), 'y' => round($y, 1), 'w' => round($w, 1), 'h' => round($h, 1),
                'role' => $signer ? ($role ?? self::UNASSIGNED) : null, 'bind' => $signer || $type === 'checkbox' ? null : self::binding($words),
                'required' => false, 'label' => mb_substr(ucfirst($words), 0, 80)];
            if ($trec !== null) {
                $known = TrecFieldMap::field($trec, $f['name']);
                $field = $known !== null
                    ? ['type' => $known['type'], 'bind' => $known['bind'], 'role' => $known['role'], 'label' => $known['label'],
                        'optional' => $known['role'] !== null && str_ends_with($known['role'], '2')] + $field
                    // Not listed: left empty for the agent, never guessed from its name. QA 28 Dec (#30): named for where it
                    // is on the page, not "Undefined 2" or "Text 22".
                    : ['type' => $f['type'] === 'checkbox' ? 'checkbox' : ($type === 'signature' ? 'signature' : 'text'), 'bind' => null,
                        'role' => $type === 'signature' ? self::UNASSIGNED : null, 'label' => self::placeLabel($f['type'] === 'checkbox', (int) $f['page'], $y, (float) $size[1])] + $field;
            } elseif (preg_match('/^(undefined|text|check ?box|dollar amt|button|field|untitled)[\s\d_\-]*$/i', trim($words)) === 1) {
                $field['label'] = self::placeLabel($type === 'checkbox', (int) $f['page'], $y, (float) $size[1]);
            }
            $fields[] = $field;
        }
        if ($trec !== null) {
            return TrecFieldMap::byPosition($fields, $sizes);
        }

        return $buyerLeft ? self::sidesByColumn($fields, $sizes) : $fields;
    }

    /** "Page 4, tick box near the top", for a box whose own name says nothing. */
    private static function placeLabel(bool $checkbox, int $page, float $y, float $height): string
    {
        $where = $y < $height / 3 ? 'near the top' : ($y < 2 * $height / 3 ? 'in the middle' : 'near the bottom');

        return 'Page '.$page.', '.($checkbox ? 'tick box' : 'box').' '.$where.' (not filled by the assistant)';
    }

    /**
     * QA 16 Dec (Lakshmi B019): TREC's signature boxes are named only "Signature1"… On each page, unassigned signature
     * boxes in two columns are the buyers (left) and the sellers (right), first and second from the top. Any other
     * layout stays unassigned for the broker to check.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<int|string, mixed>  $sizes
     * @return list<array<string, mixed>>
     */
    private static function sidesByColumn(array $fields, array $sizes): array
    {
        $byPage = [];
        foreach ($fields as $i => $f) {
            if ($f['type'] === 'signature' && $f['role'] === self::UNASSIGNED) {
                $byPage[$f['page']][] = $i;
            }
        }
        foreach ($byPage as $page => $idx) {
            $mid = (float) ($sizes[$page - 1][0] ?? 612) / 2;
            $left = array_values(array_filter($idx, fn (int $i): bool => $fields[$i]['x'] + $fields[$i]['w'] / 2 < $mid));
            $right = array_values(array_diff($idx, $left));
            if (count($left) > 3 || count($right) > 3 || ($left === [] && $right === [])) {
                continue;
            }
            // QA 19 Dec (Lakshmi B019, Usha 5): a third box in a column is that side's agent (TREC's lead-based paint
            // addendum: buyers, then the other broker, on the left; sellers, then the listing broker, on the right).
            // The second person and the agents sign only when they are on the deal.
            foreach (['buyer' => [$left, 'buyer_agent'], 'seller' => [$right, 'listing_agent']] as $side => [$list, $agent]) {
                usort($list, fn (int $a, int $b): int => $fields[$a]['y'] <=> $fields[$b]['y']);
                foreach ($list as $n => $i) {
                    $fields[$i]['role'] = $n < 2 ? $side.($n + 1) : $agent;
                    if ($n > 0) {
                        $fields[$i]['optional'] = true;
                    }
                }
            }
        }

        return $fields;
    }

    /** "Seller1Signature" / "seller_1-signature" → "seller 1 signature". */
    public static function words(string $name): string
    {
        $name = (string) preg_replace('/([a-z])([A-Z])/', '$1 $2', $name);
        $name = (string) preg_replace('/([A-Za-z])(\d)/', '$1 $2', $name);
        $name = (string) preg_replace('/(\d)([A-Za-z])/', '$1 $2', $name);

        return trim((string) preg_replace('/\s+/', ' ', strtolower((string) preg_replace('/[^A-Za-z0-9]+/', ' ', $name))));
    }

    private static function role(string $words): ?string
    {
        $n = preg_match('/\b(?:seller|owner|buyer|purchaser) ?(\d)\b/', $words, $m) === 1 ? (int) $m[1] : 1;

        return match (true) {
            preg_match('/\b(listing (agent|broker|licensee)|seller s? (agent|broker))\b/', $words) === 1 => 'listing_agent',
            preg_match('/\b((buyer|selling|cooperating) s? (agent|broker|licensee))\b/', $words) === 1 => 'buyer_agent',
            preg_match('/\b(seller|owner)\b/', $words) === 1 => 'seller'.$n,
            preg_match('/\b(buyer|purchaser)\b/', $words) === 1 => 'buyer'.$n,
            preg_match('/\b(agent|broker|licensee)\b/', $words) === 1 => 'listing_agent',
            default => null,
        };
    }

    private static function binding(string $words): ?string
    {
        // QA 16 Dec (Lakshmi B018): an email box, or a broker's or associate's own address, is never the property.
        // QA 21 Dec (Lakshmi B120, CF-02, FL-02): association forms often name a box with one word ("Seller", "Buyer",
        // "Deposit", "Financing"); those are the parties, the first deposit and the kind of loan.
        $exact = ['seller' => 'seller.names', 'sellers' => 'seller.names', 'seller s' => 'seller.names', 'buyer' => 'buyer.names', 'buyers' => 'buyer.names',
            'buyer s' => 'buyer.names', 'purchaser' => 'buyer.names', 'purchasers' => 'buyer.names', 'deposit' => 'contract.earnest_money', 'initial deposit' => 'contract.earnest_money',
            'escrow deposit' => 'contract.earnest_money', 'financing' => 'contract.financing', 'loan type' => 'contract.financing', 'type of financing' => 'contract.financing'];
        if (isset($exact[trim($words)])) {
            return $exact[trim($words)];
        }
        $notProperty = preg_match('/\b(email|e mail|associate|associates|broker|brokers|licensee|office|supervisor)\b/', $words) === 1;
        foreach (self::BINDINGS as $phrase => $bind) {
            if (preg_match('/\b'.preg_quote($phrase, '/').'\b/', $words) === 1) {
                if ($notProperty && in_array($bind, ['deal.address', 'deal.city', 'deal.postal_code'], true)) {
                    continue;
                }

                return $bind;
            }
        }

        return null;
    }
}
