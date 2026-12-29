<?php

declare(strict_types=1);

namespace Modules\Transactions\Pipeline;

use Modules\Crm\Actions\Opportunities;
use Modules\Crm\Actions\Pipelines;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\Opportunity;
use Modules\Crm\Models\Pipeline;
use Modules\Crm\Models\Stage;
use Modules\Transactions\Events\DealStatusChanged;
use Modules\Transactions\Models\Deal;

/**
 * OP1: a deal started before the contract is signed is a card in the CRM pipelines: a listing in Sellers, anything
 * else in Buyers, linked to the deal, for the deal's agent, at the deal's price and address. Never fails the deal.
 */
final class DealCards
{
    /** The deal pipeline's three steps, by the stage names of the starter Buyers and Sellers pipelines. */
    public const STAGE_NAMES = [
        'buyer' => ['new' => 'New', 'showing' => 'Showing', 'offer' => 'Offer made'],
        'seller' => ['new' => 'New', 'showing' => 'Appointment set', 'offer' => 'Listing signed'],
    ];

    public function statusChanged(DealStatusChanged $e): void
    {
        if ($e->from !== null || $e->to !== 'pre_contract') {
            return;
        }
        $deal = Deal::query()->find($e->dealId);
        if ($deal instanceof Deal) {
            try {
                $this->card($deal);
            } catch (\Throwable $x) {
                report($x);
            }
        }
    }

    public function card(Deal $deal): ?Opportunity
    {
        $contact = $deal->contact_id !== null ? Contact::query()->find($deal->contact_id) : null;
        if ($contact === null || Opportunity::query()->where('deal_id', $deal->id)->exists()) {
            return null;
        }
        $kind = $deal->type === 'listing' ? 'seller' : 'buyer';
        $all = app(Pipelines::class)->all();
        $pipeline = $all->first(fn (Pipeline $p): bool => $p->owner_user_id === null && $p->kind === $kind) ?? $all->first(fn (Pipeline $p): bool => $p->owner_user_id === null);
        if ($pipeline === null) {
            return null;
        }
        $name = self::STAGE_NAMES[$kind][(string) ($deal->getAttribute('pipeline_stage') ?? 'new')] ?? 'New';
        $stage = Stage::query()->where('pipeline_id', $pipeline->id)->where('name', $name)->first();
        $opp = app(Opportunities::class)->open($contact, $pipeline, null, ['title' => ($kind === 'seller' ? 'Selling: ' : 'Buying: ').$deal->street,
            'property' => $deal->street, 'value_cents' => $deal->price_cents > 0 ? $deal->price_cents : null, 'source' => 'deal', 'owner_user_id' => $deal->agent_user_id], $stage);
        // QA 28 Dec (BUG-088): the person already had a card (from their lead) with no value. It takes the deal's
        // price and home, so the card and the forecast show $1,850,000, not $0.
        $fill = array_filter(['deal_id' => $opp->deal_id === null ? $deal->id : null,
            'value_cents' => $opp->value_cents === null && $deal->price_cents > 0 ? $deal->price_cents : null,
            'property' => ($opp->property ?? '') === '' && $deal->street !== null ? $deal->street : null], fn ($v): bool => $v !== null);
        if ($fill !== []) {
            $opp->update($fill);
        }

        return $opp;
    }
}
