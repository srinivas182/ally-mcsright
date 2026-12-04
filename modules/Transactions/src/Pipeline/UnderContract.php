<?php

declare(strict_types=1);

namespace Modules\Transactions\Pipeline;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Support\Connections;
use Modules\Crm\Actions\Opportunities;
use Modules\Crm\Actions\Pipelines;
use Modules\Crm\Actions\Tasks;
use Modules\Crm\ContactVisibility;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\Opportunity;
use Modules\Crm\Models\Pipeline;
use Modules\Crm\Models\Stage;
use Modules\Forms\Events\PacketSealed;
use Modules\Transactions\Deals;
use Modules\Transactions\DualAgency;
use Modules\Transactions\Events\DealStatusChanged;
use Modules\Transactions\Models\Deal;

/**
 * OP3: opportunity cards and transactions, kept in step.
 *
 * - A transaction started from a card (upload the contract, describe it, or type it in) is linked to that card.
 * - When the transaction goes under contract, closes or falls through, its card moves to the pipeline's "Under contract",
 *   Closed or Lost stage.
 * - When everyone has signed a contract in RightAlly e-sign, the price and dates on it go onto the transaction, and it
 *   goes under contract by itself if it has everything that needs (the commission too). Otherwise the agent gets a task
 *   to add what is missing; nothing is guessed. Only a fully signed contract starts a transaction by itself.
 */
final class UnderContract
{
    /** The card a transaction was started from (the person on the card becomes the deal's client if it has none). */
    public function link(Deal $deal, string $cardUlid, User $by): void
    {
        $card = Opportunity::query()->where('ulid', $cardUlid)->first();
        $pipeline = $card !== null ? Pipeline::query()->find($card->pipeline_id) : null;
        $contact = $card !== null ? Contact::query()->find($card->contact_id) : null;
        if ($card === null || $pipeline === null || $contact === null || ! app(Pipelines::class)->canSee($by, $pipeline) || ! app(ContactVisibility::class)->canSee($by, $contact)) {
            return;
        }
        if ($deal->contact_id === null && ! $contact->practice) {
            $deal->update(['contact_id' => $contact->id]);
        }
        // A starter card made for this deal a moment ago is the same work: keep the card the agent started from.
        Opportunity::query()->where('deal_id', $deal->id)->whereKeyNot($card->id)->where('source', 'deal')->delete();
        $card->update(['deal_id' => $deal->id]);
    }

    public function dealStatus(DealStatusChanged $e): void
    {
        if ($e->from === null) {
            return;
        }
        $card = Opportunity::query()->where('deal_id', $e->dealId)->latest('id')->first();
        if ($card === null) {
            return;
        }
        $stage = $this->stageFor($card, $e->to);
        if ($stage !== null) {
            try {
                app(Opportunities::class)->move($card, $stage, null);
            } catch (\Throwable $x) {
                report($x);
            }
        }
    }

    public function sealed(PacketSealed $e): void
    {
        try {
            $this->fromSignedContract($e->packetUlid);
        } catch (\Throwable $x) {
            report($x);
        }
    }

    /** @return 'started'|'task'|null what happened */
    public function fromSignedContract(string $packetUlid): ?string
    {
        $db = DB::connection(Connections::cell());
        $packet = $db->table('form_packets')->where('ulid', $packetUlid)->first();
        $deal = $packet !== null && $packet->deal_id !== null ? Deal::query()->find((int) $packet->deal_id) : null;
        if ($deal === null || $deal->status !== 'pre_contract') {
            return null;
        }
        $terms = $this->terms((int) $packet->id);
        if ($terms === []) {
            return null; // not a contract: no price or dates on it (a disclosure, an agreement with the agent…)
        }
        $deal->update(array_filter(['price_cents' => $terms['price_cents'] ?? null, 'contract_date' => $terms['contract_date'] ?? null,
            'closing_date' => $terms['closing_date'] ?? null], fn ($v): bool => $v !== null));
        $agent = User::query()->find($deal->agent_user_id);
        if (! $agent instanceof User) {
            return null;
        }
        $card = Opportunity::query()->where('deal_id', $deal->id)->latest('id')->first();

        $missing = [];
        foreach (['price_cents' => 'the price', 'contract_date' => 'the contract date', 'closing_date' => 'the closing date', 'gci_cents' => 'the commission'] as $k => $what) {
            if (in_array($deal->getAttribute($k), [null, 0, ''], true)) {
                $missing[] = $what;
            }
        }
        if ($missing === [] && $deal->type !== 'dual' && ! DualAgency::isBuyerSide($deal)) {
            try {
                app(Deals::class)->moveTo($deal, 'under_contract', $agent, ['price_cents' => $deal->price_cents, 'gci_cents' => $deal->gci_cents,
                    'contract_date' => $deal->contract_date?->toDateString(), 'closing_date' => $deal->closing_date?->toDateString()]);

                return 'started'; // the card follows through dealStatus()
            } catch (ValidationException $x) {
                $missing = [implode(' ', $x->validator->errors()->all())];
            }
        }
        if ($card !== null && ($stage = $this->stageFor($card, 'under_contract')) !== null) {
            app(Opportunities::class)->move($card, $stage, null);
        }
        $contact = $deal->contact_id !== null ? Contact::query()->find($deal->contact_id) : null;
        app(Tasks::class)->create($contact, ['title' => mb_substr("Contract signed for {$deal->street}: confirm it to start the transaction", 0, 200), 'due' => 'today', 'priority' => 'high',
            'notes' => 'Everyone signed in RightAlly. Open the deal ('.url('/deals/'.$deal->ulid).') and add '.implode(', ', $missing).', then put it under contract.'], $agent);

        return 'task';
    }

    private function stageFor(Opportunity $card, string $dealStatus): ?Stage
    {
        $q = Stage::query()->where('pipeline_id', $card->pipeline_id);
        $stage = match ($dealStatus) {
            'under_contract' => $q->where('under_contract', true)->first(),
            'closed' => $q->where('outcome', 'won')->first(),
            'fell_through' => $q->where('outcome', 'lost')->first(),
            default => null,
        };

        return $stage !== null && $stage->id !== $card->stage_id ? $stage : null;
    }

    /**
     * The price and dates written on a signed packet's forms (fields bound to the deal's price, contract date and
     * closing date).
     *
     * @return array{price_cents?: int, contract_date?: string, closing_date?: string}
     */
    private function terms(int $packetId): array
    {
        $db = DB::connection(Connections::cell());
        $out = [];
        foreach ($db->table('form_packet_forms')->where('packet_id', $packetId)->orderBy('sort')->get() as $form) {
            $fields = (array) json_decode((string) $db->table('form_templates')->where('id', $form->template_id)->value('fields'), true);
            $values = (array) json_decode((string) $form->values, true);
            foreach ($fields as $f) {
                $bind = is_array($f) ? ($f['bind'] ?? null) : null;
                $value = is_array($f) && isset($f['key']) ? trim((string) ($values[$f['key']] ?? '')) : '';
                if ($value === '') {
                    continue;
                }
                if ($bind === 'deal.price' && ! isset($out['price_cents']) && ($cents = self::cents($value)) !== null) {
                    $out['price_cents'] = $cents;
                } elseif (in_array($bind, ['deal.contract_date', 'deal.closing_date'], true) && ($date = self::date($value)) !== null) {
                    $out[$bind === 'deal.contract_date' ? 'contract_date' : 'closing_date'] ??= $date;
                }
            }
        }

        return $out;
    }

    private static function cents(string $v): ?int
    {
        $n = preg_replace('/[^0-9.]/', '', $v);

        return $n !== null && $n !== '' && is_numeric($n) && (float) $n > 0 ? (int) round((float) $n * 100) : null;
    }

    private static function date(string $v): ?string
    {
        try {
            return CarbonImmutable::parse($v)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
