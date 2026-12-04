<?php

declare(strict_types=1);

namespace Modules\Crm\Actions;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Enums\Lifecycle;
use Modules\Crm\Events\ContactStageChanged;
use Modules\Crm\Events\OpportunityStageChanged;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\Lead;
use Modules\Crm\Models\Opportunity;
use Modules\Crm\Models\Pipeline;
use Modules\Crm\Models\Stage;

/**
 * OP1: pipeline cards. A card belongs to one person and one pipeline; moving it to a stage keeps its status (open, won,
 * lost) in step, notes the move on the person's timeline, and keeps the person's own "pipeline stage" as a copy of their
 * latest card so the contact page, lists and older screens keep showing it. New leads get a card in the first stage.
 */
final class Opportunities
{
    public function __construct(private readonly Pipelines $pipelines, private readonly Timeline $timeline) {}

    /**
     * A card for this person in this pipeline (their open one if they already have it), in the given stage or the first.
     *
     * @param  array{title?: string|null, value_cents?: int|null, expected_close?: string|null, property?: string|null, source?: string|null, lead_id?: int|null, deal_id?: int|null, owner_user_id?: int|null}  $attrs
     */
    public function open(Contact $contact, Pipeline $pipeline, ?User $by, array $attrs = [], ?Stage $stage = null, bool $moved = false): Opportunity
    {
        $existing = Opportunity::query()->where('contact_id', $contact->id)->where('pipeline_id', $pipeline->id)->where('status', 'open')->latest('id')->first();
        if ($existing !== null) {
            return $existing;
        }
        $stage ??= Stage::query()->where('pipeline_id', $pipeline->id)->whereNull('outcome')->orderBy('sort')->first()
            ?? throw ValidationException::withMessages(['pipeline' => 'This pipeline has no stages yet.']);
        if ($stage->pipeline_id !== $pipeline->id) {
            throw ValidationException::withMessages(['stage' => 'That stage is in another pipeline.']);
        }
        $opp = Opportunity::query()->create(array_filter($attrs, fn ($v): bool => $v !== null) + [
            'contact_id' => $contact->id, 'pipeline_id' => $pipeline->id, 'stage_id' => $stage->id,
            'owner_user_id' => $attrs['owner_user_id'] ?? $contact->owner_user_id, 'status' => in_array($stage->outcome, ['won', 'lost'], true) ? $stage->outcome : 'open',
            'stage_changed_at' => CarbonImmutable::now(),
        ]);
        $this->mirror($contact, $opp, $stage, $by, ! $moved);

        return $opp;
    }

    /**
     * Moves a card to another stage of its pipeline (Closed marks it won, Lost marks it lost). $by is null when the
     * move follows the transaction (under contract, closed, fell through) rather than a person.
     */
    public function move(Opportunity $opp, Stage $stage, ?User $by): Opportunity
    {
        if ($stage->pipeline_id !== $opp->pipeline_id) {
            throw ValidationException::withMessages(['stage' => 'That stage is in another pipeline.']);
        }
        if ($opp->stage_id === $stage->id) {
            return $opp;
        }
        $from = $opp->stage_id;
        $status = in_array($stage->outcome, ['won', 'lost'], true) ? $stage->outcome : 'open';
        $opp->update(['stage_id' => $stage->id, 'stage_changed_at' => CarbonImmutable::now(), 'status' => $status,
            'closed_at' => $status === 'open' ? null : ($opp->closed_at ?? CarbonImmutable::now())]);
        $contact = Contact::query()->findOrFail($opp->contact_id);
        $this->mirror($contact, $opp, $stage, $by, false);
        OpportunityStageChanged::dispatch($opp->tenant_id, $opp->id, $from, $stage->id, $by?->id);

        return $opp;
    }

    /** The person's card in the stage's pipeline moves there (a card is made when they have none in that pipeline). */
    public function moveContact(Contact $contact, Stage $stage, User $by): Opportunity
    {
        $pipeline = Pipeline::query()->findOrFail($stage->pipeline_id);
        $opp = Opportunity::query()->where('contact_id', $contact->id)->where('pipeline_id', $pipeline->id)->orderByRaw("status = 'open' desc")->latest('id')->first();
        if ($opp === null) {
            return $this->open($contact, $pipeline, $by, ['source' => 'moved'], $stage, true);
        }

        return $this->move($opp, $stage, $by);
    }

    /**
     * A new lead's card: Sellers for people selling, otherwise Buyers (the brokerage's first pipeline of that kind), in
     * its first stage, for the lead's agent, unless they already have an open card there. Never fails the lead.
     */
    public function forLead(Lead $lead): ?Opportunity
    {
        $contact = $lead->contact_id !== null ? Contact::query()->find($lead->contact_id) : null;
        if ($contact === null) {
            return null;
        }
        try {
            $kind = $lead->intent === 'sell' ? 'seller' : 'buyer';
            $all = $this->pipelines->all();
            $pipeline = $all->first(fn (Pipeline $p): bool => $p->owner_user_id === null && $p->kind === $kind) ?? $all->first(fn (Pipeline $p): bool => $p->owner_user_id === null);
            if ($pipeline === null || Opportunity::query()->where('contact_id', $contact->id)->where('status', 'open')->where('pipeline_id', $pipeline->id)->exists()) {
                return null;
            }

            return $this->open($contact, $pipeline, null, ['title' => self::leadTitle($lead), 'source' => $lead->source, 'lead_id' => $lead->id, 'property' => $lead->property,
                'value_cents' => $lead->price_max !== null ? $lead->price_max * 100 : null, 'owner_user_id' => $lead->assigned_user_id ?? $contact->owner_user_id]);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** The lead's agent takes over the card it made, while nobody else has it. */
    public function leadAssigned(Lead $lead): void
    {
        if ($lead->assigned_user_id !== null) {
            Opportunity::query()->where('lead_id', $lead->id)->where('status', 'open')
                ->where(fn ($q) => $q->whereNull('owner_user_id')->orWhere('owner_user_id', '!=', $lead->assigned_user_id))
                ->update(['owner_user_id' => $lead->assigned_user_id]);
        }
    }

    /**
     * @param  array{title?: string|null, value_cents?: int|null, expected_close?: string|null, property?: string|null, owner_user_id?: int|null}  $in
     */
    public function update(Opportunity $opp, array $in): Opportunity
    {
        $opp->update(array_intersect_key($in, array_flip(['title', 'value_cents', 'expected_close', 'property', 'owner_user_id'])));

        return $opp;
    }

    private static function leadTitle(Lead $lead): string
    {
        $what = match ($lead->intent) {
            'sell' => 'Selling', 'rent' => 'Renting', default => 'Buying'
        };

        return mb_substr($what.($lead->property !== null && $lead->property !== '' ? ': '.$lead->property : ($lead->zip !== null ? ' in '.$lead->zip : '')), 0, 120);
    }

    /** The person's own stage follows their latest card; their lifecycle moves on as it did before cards. */
    private function mirror(Contact $contact, Opportunity $opp, Stage $stage, ?User $by, bool $new): void
    {
        $pipeline = Pipeline::query()->findOrFail($stage->pipeline_id);
        $changes = ['pipeline_id' => $pipeline->id, 'stage_id' => $stage->id, 'stage_changed_at' => CarbonImmutable::now()];
        if ($stage->outcome === 'won') {
            $changes['lifecycle'] = Lifecycle::PastClient;
            $changes['closed_on'] = $contact->closed_on ?? CarbonImmutable::today();
            $changes['rhythm'] = $contact->rhythm ?? 'A';
        } elseif ($stage->outcome === null && $contact->lifecycle === Lifecycle::Lead && $stage->sort >= 2) {
            $changes['lifecycle'] = Lifecycle::Active;
        }
        // A private pipeline stays private: the person's brokerage stage and shared timeline are left as they were.
        if ($pipeline->owner_user_id !== null) {
            return;
        }
        $contact->update($changes);
        $this->timeline->system($contact, ($new ? 'Added to ' : 'Moved to ')."{$pipeline->name}: {$stage->name}", $by?->id);
        // Workflows react to a person moving a card, not to a new lead's card appearing in the first stage.
        if ($by !== null) {
            ContactStageChanged::dispatch($contact->tenant_id, $contact->id, $stage->id, $by->id);
        }
    }
}
