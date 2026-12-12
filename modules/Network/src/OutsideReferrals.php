<?php

declare(strict_types=1);

namespace Modules\Network;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Core\Notices\Notices;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\TenantContext;
use Modules\Crm\Actions\Timeline;
use Modules\Crm\ContactVisibility;
use Modules\Crm\CrmAccess;
use Modules\Crm\Models\Contact;
use stdClass;

/**
 * Referrals to agents outside RightAlly (owner's request, Dec 2026).
 *
 * - The agent says who the client is, what they need, which agent and brokerage they're going to, and the fee.
 * - Their broker approves or declines it first: referral fees are paid brokerage to brokerage, never agent to agent.
 * - Once approved, the agent prints or sends the referral agreement and keeps it up to date (under contract, closed,
 *   didn't work out); the broker marks the fee as received.
 * - RightAlly moves no money and contacts no one: the agent passes the referral on themselves.
 */
final class OutsideReferrals
{
    public const STATUSES = ['waiting' => 'Waiting for your broker', 'approved' => 'Approved: pass it on', 'declined' => 'Not approved',
        'under_contract' => 'Under contract', 'closed' => 'Closed', 'fell_through' => "Didn't work out"];

    public function __construct(private readonly TenantContext $tenants, private readonly Profiles $profiles, private readonly ContactVisibility $visibility) {}

    /**
     * @param  array{contact?: string|null, client_name: string, side: string, area: string, needs?: string|null, to_name: string, to_brokerage: string, to_state?: string|null, to_licence?: string|null, to_email?: string|null, to_phone?: string|null, fee_percent?: string|null, client_agreed: bool}  $in
     */
    public function send(User $by, array $in): string
    {
        if (! $in['client_agreed']) {
            throw ValidationException::withMessages(['client_agreed' => 'Tick that your client agreed to you passing on their details.']);
        }
        if (! in_array($in['side'], ['buyer', 'seller'], true) || trim($in['area']) === '' || trim($in['client_name']) === '') {
            throw ValidationException::withMessages(['side' => 'Say who the client is, whether they are buying or selling, and where.']);
        }
        if (trim($in['to_name']) === '' || trim($in['to_brokerage']) === '') {
            throw ValidationException::withMessages(['to_name' => "Enter the agent's name and their brokerage."]);
        }
        if (trim((string) ($in['to_email'] ?? '')) === '' && trim((string) ($in['to_phone'] ?? '')) === '') {
            throw ValidationException::withMessages(['to_email' => "Enter the agent's email or phone."]);
        }
        $fee = isset($in['fee_percent']) && $in['fee_percent'] !== '' ? (string) $in['fee_percent'] : $this->profiles->brokerage()['default_fee_percent'];
        if (! is_numeric($fee) || (float) $fee <= 0 || (float) $fee > 50) {
            throw ValidationException::withMessages(['fee_percent' => 'Enter a referral fee between 1% and 50%.']);
        }
        $contact = null;
        if (($in['contact'] ?? null) !== null && $in['contact'] !== '') {
            $contact = Contact::query()->where('ulid', $in['contact'])->first();
            if (! $contact instanceof Contact || ! $this->visibility->canSee($by, $contact)) {
                throw ValidationException::withMessages(['contact' => 'Choose one of your own contacts.']);
            }
        }
        $ulid = (string) Str::ulid();
        $short = static fn (mixed $v, int $n): ?string => is_string($v) && trim($v) !== '' ? mb_substr(trim($v), 0, $n) : null;
        $this->table()->insert(['ulid' => $ulid, 'tenant_id' => $this->tenants->id(), 'user_id' => $by->id, 'contact_id' => $contact?->id,
            'client_name' => mb_substr(trim($in['client_name']), 0, 120), 'side' => $in['side'], 'area' => mb_substr(trim($in['area']), 0, 120), 'needs' => $short($in['needs'] ?? null, 600),
            'to_name' => mb_substr(trim($in['to_name']), 0, 120), 'to_brokerage' => mb_substr(trim($in['to_brokerage']), 0, 160),
            'to_state' => ($s = $short($in['to_state'] ?? null, 2)) !== null ? mb_strtoupper($s) : null, 'to_licence' => $short($in['to_licence'] ?? null, 40),
            'to_email' => $short($in['to_email'] ?? null, 190), 'to_phone' => $short($in['to_phone'] ?? null, 30), 'fee_percent' => round((float) $fee, 2),
            'status' => 'waiting', 'created_at' => now(), 'updated_at' => now()]);
        if ($contact instanceof Contact) {
            app(Timeline::class)->system($contact, 'Referral to '.trim($in['to_name']).' ('.trim($in['to_brokerage']).') sent to the broker for approval', $by->id);
        }
        foreach ($this->approvers() as $broker) {
            if ($broker->id !== $by->id) {
                app(Notices::class)->add($broker, 'referral_approval', $by->name.' wants to refer a client',
                    $by->name.' wants to refer '.trim($in['client_name']).' to '.trim($in['to_name']).' at '.trim($in['to_brokerage']).' for a '.self::pct($fee).' referral fee. Approve or decline it.',
                    '/network/outside');
            }
        }
        app(AuditLogger::class)->record('network.outside.sent', metadata: ['referral' => $ulid, 'fee' => $fee]);

        return $ulid;
    }

    /** The broker approves or declines a referral. */
    public function decide(User $by, string $ulid, bool $approve, ?string $note): void
    {
        abort_unless(CrmAccess::manager($by), 403);
        $row = $this->find($ulid);
        if ($row->status !== 'waiting') {
            throw ValidationException::withMessages(['referral' => 'This referral has already been decided.']);
        }
        $note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null;
        $this->table()->where('id', $row->id)->update(['status' => $approve ? 'approved' : 'declined', 'broker_note' => $note, 'decided_by' => $by->id,
            'decided_at' => now(), 'updated_at' => now()]);
        $agent = User::query()->find($row->user_id);
        if ($agent instanceof User && $agent->id !== $by->id) {
            app(Notices::class)->add($agent, 'referral_decided', $approve ? 'Your referral is approved' : 'Your referral was not approved',
                ($approve ? 'You can now pass '.$row->client_name.' on to '.$row->to_name.'. Send them the referral agreement.' : $by->name.' did not approve referring '.$row->client_name.' to '.$row->to_name.'.')
                .($note !== null ? ' Note: '.$note : ''), '/network/outside');
        }
        app(AuditLogger::class)->record($approve ? 'network.outside.approved' : 'network.outside.declined', metadata: ['referral' => $ulid], severity: 'notice');
    }

    /** The sending agent keeps it up to date once approved. */
    public function update(User $by, string $ulid, string $status): void
    {
        $row = $this->find($ulid);
        if ((int) $row->user_id !== $by->id && ! CrmAccess::manager($by)) {
            abort(403);
        }
        if (! in_array($status, ['under_contract', 'closed', 'fell_through'], true) || in_array($row->status, ['waiting', 'declined'], true)) {
            throw ValidationException::withMessages(['status' => 'This referral needs your broker\'s approval first.']);
        }
        $this->table()->where('id', $row->id)->update(['status' => $status, 'updated_at' => now()]);
        if ($status === 'closed') {
            foreach ($this->approvers() as $broker) {
                app(Notices::class)->add($broker, 'referral_closed', 'A referral closed: a fee is due',
                    $row->client_name.' closed with '.$row->to_name.' ('.$row->to_brokerage.'). Their brokerage owes yours a '.self::pct((string) $row->fee_percent).' referral fee.', '/network/outside');
            }
        }
    }

    /** The broker marks the referral fee as received. */
    public function feeReceived(User $by, string $ulid): void
    {
        abort_unless(CrmAccess::manager($by), 403);
        $row = $this->find($ulid);
        if ($row->status !== 'closed') {
            throw ValidationException::withMessages(['referral' => 'Mark it closed first.']);
        }
        $this->table()->where('id', $row->id)->update(['fee_received_at' => now(), 'updated_at' => now()]);
        app(AuditLogger::class)->record('network.outside.fee_received', metadata: ['referral' => $ulid], severity: 'notice');
    }

    /**
     * The agent's own referrals; for a broker, also everyone's (waiting ones first).
     *
     * @return array{mine: list<array<string, mixed>>, team: list<array<string, mixed>>}
     */
    public function forUser(User $user): array
    {
        $rows = fn (Builder $q): array => array_values($q->orderByRaw("status = 'waiting' desc")->orderByDesc('id')->limit(200)->get()->map(fn (stdClass $r): array => $this->card($r))->all());

        return ['mine' => $rows($this->table()->where('user_id', $user->id)),
            'team' => CrmAccess::manager($user) ? $rows($this->table()->where('user_id', '!=', $user->id)) : []];
    }

    /**
     * What the printable referral agreement says.
     *
     * @return array<string, mixed>
     */
    public function agreement(User $by, string $ulid): array
    {
        $row = $this->find($ulid);
        if ((int) $row->user_id !== $by->id && ! CrmAccess::manager($by)) {
            abort(403);
        }
        abort_if(in_array($row->status, ['waiting', 'declined'], true), 404);
        $agent = self::person($row->user_id);
        $broker = self::person($row->decided_by);

        return $this->card($row) + ['brokerage' => (string) $this->tenants->current()->name, 'agent' => $agent !== null ? $agent->name : '', 'agent_email' => $agent !== null ? (string) $agent->email : '',
            'broker' => $broker !== null ? $broker->name : '', 'approved_on' => $row->decided_at !== null ? date('F j, Y', (int) strtotime((string) $row->decided_at)) : ''];
    }

    /** @return array<string, mixed> */
    private function card(stdClass $r): array
    {
        $agent = self::person($r->user_id);

        return ['ulid' => (string) $r->ulid, 'client' => (string) $r->client_name, 'side' => (string) $r->side, 'area' => (string) $r->area, 'needs' => $r->needs,
            'to_name' => (string) $r->to_name, 'to_brokerage' => (string) $r->to_brokerage, 'to_state' => $r->to_state, 'to_licence' => $r->to_licence,
            'to_email' => $r->to_email, 'to_phone' => $r->to_phone, 'fee' => self::pct((string) $r->fee_percent), 'status' => (string) $r->status,
            'status_label' => self::STATUSES[$r->status] ?? (string) $r->status, 'note' => $r->broker_note, 'agent' => $agent !== null ? $agent->name : '',
            'fee_received' => $r->fee_received_at !== null, 'sent_on' => date('M j, Y', (int) strtotime((string) $r->created_at))];
    }

    private static function person(mixed $id): ?User
    {
        $user = is_numeric($id) ? User::query()->find((int) $id) : null;

        return $user instanceof User ? $user : null;
    }

    private static function pct(string $fee): string
    {
        return rtrim(rtrim(number_format((float) $fee, 2, '.', ''), '0'), '.').'%';
    }

    /** @return list<User> */
    private function approvers(): array
    {
        return array_values(User::query()->where('status', UserStatus::Active)->limit(500)->get()->filter(fn (User $u): bool => CrmAccess::manager($u))->take(20)->all());
    }

    private function find(string $ulid): stdClass
    {
        /** @var stdClass|null $row */
        $row = $this->table()->where('ulid', $ulid)->first();

        return $row ?? abort(404);
    }

    private function table(): Builder
    {
        return DB::connection(Connections::cell())->table('network_outside_referrals');
    }
}
