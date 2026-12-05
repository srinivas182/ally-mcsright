<?php

declare(strict_types=1);

namespace Modules\Forms\Contracts;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Core\Notices\Notices;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\TenantContext;
use Modules\Forms\Templates;
use Modules\Transactions\Models\Deal;
use stdClass;

/**
 * CA3 (Dec 2026): a contract made by the contract assistant goes to the broker before the client (owner's decision:
 * on by default). The agent presses "Send to my broker"; the broker (or staff who manage forms) approves it or sends
 * it back with a note. Any change to the filled-in values after approval needs a new approval.
 */
final class BrokerReview
{
    public static function on(): bool
    {
        $v = DB::connection(Connections::cell())->table('form_settings')->value('contracts_need_broker');

        return $v === null || (bool) $v;
    }

    public static function set(bool $on, User $by): void
    {
        if (! Templates::manages($by)) {
            throw ValidationException::withMessages(['contracts_need_broker' => 'Only the broker or office staff can change this.']);
        }
        DB::connection(Connections::cell())->table('form_settings')->updateOrInsert(['tenant_id' => app(TenantContext::class)->id()],
            ['contracts_need_broker' => $on, 'updated_at' => now(), 'created_at' => now()]);
        app(AuditLogger::class)->record('forms.contract_review.setting', metadata: ['on' => $on], severity: 'notice');
    }

    /** Why the packet can't be sent to the client yet, or null. */
    public static function sendProblem(stdClass $packet): ?string
    {
        if (! (bool) ($packet->contract ?? false) || ! self::on()) {
            return null;
        }
        if ($packet->broker_status === 'approved' && $packet->broker_hash === self::hash((int) $packet->id)) {
            return null;
        }

        return match ($packet->broker_status) {
            'waiting' => 'Your broker is checking this contract.',
            'returned' => 'Your broker asked for a change. Make it, then send it to your broker again.',
            'approved' => 'The contract changed after your broker approved it. Send it to your broker again.',
            default => 'Your broker approves contracts before they go to the client. Press "Send to my broker".',
        };
    }

    /** The agent sends the contract to the broker. */
    public function send(string $packetUlid, User $by): void
    {
        [$packet, $deal] = self::packet($packetUlid);
        if (! (Templates::manages($by) || $deal->agent_user_id === $by->id || $deal->agent_user_id === $by->assisted_user_id)) {
            throw ValidationException::withMessages(['packet' => 'Only the deal\'s agent can send this to the broker.']);
        }
        if ($packet->status !== 'draft') {
            throw ValidationException::withMessages(['packet' => 'This contract has already been sent.']);
        }
        DB::connection(Connections::cell())->table('form_packets')->where('id', $packet->id)
            ->update(['broker_status' => 'waiting', 'broker_note' => null, 'broker_hash' => null, 'updated_at' => now()]);
        foreach (User::query()->whereIn('kind', [UserKind::Owner, UserKind::Staff])->where('status', UserStatus::Active)->get() as $m) {
            if (Templates::manages($m) && $m->id !== $by->id) {
                app(Notices::class)->add($m, 'contract_review', "{$by->name} sent a contract to check", $deal->street.': approve it or send it back with a note.',
                    '/forms/packets/'.$packetUlid);
            }
        }
        app(AuditLogger::class)->record('forms.contract_review.sent', $deal, metadata: ['packet' => $packetUlid], label: $deal->street);
    }

    /** The broker approves, or sends it back with a note. */
    public function decide(string $packetUlid, bool $approve, ?string $note, User $by): void
    {
        if (! Templates::manages($by)) {
            throw ValidationException::withMessages(['packet' => 'Only the broker or office staff approve contracts.']);
        }
        [$packet, $deal] = self::packet($packetUlid);
        if ($packet->broker_status !== 'waiting') {
            throw ValidationException::withMessages(['packet' => 'This contract is not waiting for approval.']);
        }
        $note = trim(strip_tags((string) $note));
        if (! $approve && $note === '') {
            throw ValidationException::withMessages(['note' => 'Tell the agent what to change.']);
        }
        DB::connection(Connections::cell())->table('form_packets')->where('id', $packet->id)->update(['broker_status' => $approve ? 'approved' : 'returned',
            'broker_note' => $note !== '' ? mb_substr($note, 0, 1000) : null, 'broker_by' => $by->id, 'broker_at' => now(),
            'broker_hash' => $approve ? self::hash((int) $packet->id) : null, 'updated_at' => now()]);
        $agent = User::query()->find($deal->agent_user_id);
        if ($agent instanceof User) {
            app(Notices::class)->add($agent, 'contract_decided', $approve ? 'Your broker approved the contract' : 'Your broker asked for a change to the contract',
                $deal->street.($approve ? ': you can send it to your client now.' : ': '.$note), '/forms/packets/'.$packetUlid, ! $approve);
        }
        app(AuditLogger::class)->record($approve ? 'forms.contract_review.approved' : 'forms.contract_review.returned', $deal,
            metadata: ['packet' => $packetUlid, 'note' => $note !== '' ? $note : null], severity: 'notice', label: $deal->street);
    }

    /** @return array{status: string|null, note: string|null, needed: bool, can_decide: bool} */
    public static function state(stdClass $packet, User $viewer): array
    {
        $needed = (bool) ($packet->contract ?? false) && self::on();
        $status = $packet->broker_status;
        if ($status === 'approved' && $packet->broker_hash !== self::hash((int) $packet->id)) {
            $status = 'changed';
        }

        return ['status' => $status, 'note' => $packet->broker_note, 'needed' => $needed, 'can_decide' => Templates::manages($viewer)];
    }

    /** What the broker approved: the filled-in values of every form. */
    private static function hash(int $packetId): string
    {
        return hash('sha256', (string) json_encode(DB::connection(Connections::cell())->table('form_packet_forms')->where('packet_id', $packetId)
            ->orderBy('id')->get(['template_id', 'values'])->all()));
    }

    /** @return array{0: stdClass, 1: Deal} */
    private static function packet(string $ulid): array
    {
        $packet = DB::connection(Connections::cell())->table('form_packets')->where('ulid', $ulid)->first();
        if (! $packet instanceof stdClass || ! (bool) $packet->contract) {
            throw ValidationException::withMessages(['packet' => 'This is not a contract from the contract assistant.']);
        }

        return [$packet, Deal::query()->findOrFail((int) $packet->deal_id)];
    }
}
