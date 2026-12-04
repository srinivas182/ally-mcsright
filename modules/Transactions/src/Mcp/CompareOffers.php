<?php

declare(strict_types=1);

namespace Modules\Transactions\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\RightAllyTool;
use Modules\Transactions\DealAccess;
use Modules\Transactions\Models\Deal;
use Modules\Transactions\Offers\Compare;
use Modules\Transactions\Offers\Offers;

/**
 * AI-10: the offers on a listing, side by side, best estimated net first: price, financing, earnest money, option
 * days, closing, contingencies and how sure each is to close. Never the buyers' names (Fair Housing). Read-only:
 * countering and accepting stay on the offers page.
 */
#[Description('Compare the offers on a listing: price, estimated net to the seller, financing, earnest money, option days, closing date, contingencies and how likely each is to close, best net first. Read-only; countering or accepting is done on the offers page. Give the deal id of the listing.')]
#[IsReadOnly]
final class CompareOffers extends RightAllyTool
{
    protected string $name = 'compare_offers';

    public function schema(JsonSchema $schema): array
    {
        return ['deal_id' => $schema->string()->description('The listing\'s deal id from my_deals')->required()];
    }

    protected function allows(User $user): bool
    {
        return $user->kind !== UserKind::HqStaff;
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        $id = (string) $request->validate(['deal_id' => ['required', 'string', 'size:26']])['deal_id'];
        $deal = Deal::query()->where('ulid', $id)->first();
        if ($deal === null || ! DealAccess::canSee($user, $deal)) {
            throw ValidationException::withMessages(['deal_id' => 'No deal with that id that you can see.']);
        }
        if (! Offers::forListing($deal)) {
            throw ValidationException::withMessages(['deal_id' => 'Offers are compared on listings; this is a buyer deal.']);
        }
        $usd = fn (?int $c): ?string => $c === null ? null : '$'.number_format(intdiv($c, 100));

        return ['deal' => $deal->street, 'list_price' => $usd($deal->price_cents), 'page' => url('/deals/'.$deal->ulid.'/offers'),
            'offers' => array_map(fn (array $o): array => ['offer' => $o['label'], 'status' => $o['status'], 'price' => $usd($o['price_cents']),
                'escalates_to' => $usd($o['escalation_cap_cents']), 'estimated_net' => $usd($o['net']['net_cents']), 'financing' => $o['financing'],
                'down_percent' => $o['down_percent'], 'proof' => $o['proof'], 'earnest_money' => $usd($o['earnest_cents']), 'option_days' => $o['option_days'],
                'closing' => $o['closing_date'], 'contingencies' => $o['contingencies'], 'appraisal_gap' => $usd($o['appraisal_gap_cents']),
                'likely_to_close' => $o['certainty']['grade'], 'why' => $o['certainty']['reasons']], Compare::table($deal, Offers::all($deal), false))];
    }
}
