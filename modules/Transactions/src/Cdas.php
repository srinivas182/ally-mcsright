<?php

declare(strict_types=1);

namespace Modules\Transactions;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Compensation\Models\Calculation;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\TenantContext;
use Modules\Transactions\Models\Deal;
use Modules\Transactions\Models\Item;

/**
 * Commission disbursement authorisations (specs/transactions/01): generated from the deal's commission
 * calculation, versioned (a new version supersedes the old one and its link), approved by someone other
 * than the deal's agent, and sent only to a verified title company through a tracked link the title
 * officer acknowledges. The title-facing CDA shows the gross commission, any outside referral and the
 * remainder payable to the brokerage — never agents' internal splits, never full bank numbers.
 */
final class Cdas
{
    public function __construct(private readonly TenantContext $tenants, private readonly TitleDesk $desk) {}

    public function generate(Deal $deal, User $by): string
    {
        $calc = $deal->calculation_id !== null ? Calculation::query()->find($deal->calculation_id) : null;
        if ($calc === null) {
            throw ValidationException::withMessages(['cda' => 'Put the deal under contract first, so the commission is calculated.']);
        }
        $gci = (int) ($calc->result['gci_cents'] ?? 0);
        $referral = (int) ($calc->result['outside_referral_cents'] ?? 0);
        // Referral fees title pays directly get their own line; ones the brokerage pays stay in its amount.
        $shares = app(Referrals::class)->amounts($deal, $referral);
        $byTitle = $shares === [] ? $referral : array_sum(array_column(array_filter($shares, fn ($r) => $r['paid_by'] === 'title'), 'cents'));
        $payees = [];
        if ($byTitle > 0) {
            $names = array_column(array_filter($shares, fn ($r) => $r['paid_by'] === 'title'), 'brokerage');
            $payees[] = ['name' => $names !== [] ? implode(', ', $names) : 'Referring brokerage', 'role' => 'Outside referral fee', 'amount_cents' => $byTitle];
        }
        // Option (where the state allows): title pays agents their net commission directly.
        $direct = [];
        if ((bool) DB::connection(Connections::cell())->table('tx_settings')->value('cda_agents_direct')) {
            foreach ((array) ($calc->result['agents'] ?? []) as $row) {
                $direct[(int) $row['user_id']] = ($direct[(int) $row['user_id']] ?? 0) + (int) $row['agent_net_cents'];
                if ((int) ($row['team_split_cents'] ?? 0) > 0 && isset($row['team_leader_user_id'])) {
                    $direct[(int) $row['team_leader_user_id']] = ($direct[(int) $row['team_leader_user_id']] ?? 0) + (int) $row['team_split_cents'];
                }
            }
            foreach ($direct as $userId => $cents) {
                $payees[] = ['name' => (string) User::query()->find($userId)?->name, 'role' => 'Agent commission (paid directly)', 'amount_cents' => $cents];
            }
        }
        $wire = $this->desk->wire();
        $payees[] = ['name' => (string) $this->tenants->current()->name, 'role' => 'Brokerage (all remaining commission)', 'amount_cents' => $gci - $byTitle - array_sum($direct),
            'account' => $wire['last4'] !== null ? "{$wire['bank']} account ending {$wire['last4']}, verified ".substr((string) $wire['verified_at'], 0, 10) : null];
        if (array_sum(array_column($payees, 'amount_cents')) !== $gci) {
            throw ValidationException::withMessages(['cda' => 'The payees do not add up to the commission.']);
        }

        $parties = DB::connection(Connections::cell())->table('tx_parties')->where('deal_id', $deal->id)->whereIn('role', ['buyer', 'seller'])->get();
        $payload = [
            'property' => trim("{$deal->street}, {$deal->city} {$deal->state_code} {$deal->postal_code}"), 'mls' => $deal->mls_number,
            'buyers' => $parties->where('role', 'buyer')->pluck('name')->values()->all(), 'sellers' => $parties->where('role', 'seller')->pluck('name')->values()->all(),
            'price_cents' => $deal->price_cents, 'closing_date' => $deal->closing_date?->toDateString(), 'gci_cents' => $gci, 'payees' => $payees,
            'brokerage' => (string) $this->tenants->current()->name, 'agents_paid_by_title' => (object) $direct,
            'wire_warning' => 'Pay only to the brokerage\'s verified account on file. Never follow emailed or texted changes to payment instructions — call the brokerage on a number you already know.',
        ];

        $db = DB::connection(Connections::cell());

        return $db->transaction(function () use ($db, $deal, $payload, $by): string {
            $db->table('tx_cdas')->where('deal_id', $deal->id)->whereNot('status', 'superseded')->update(['status' => 'superseded', 'token_hash' => null, 'updated_at' => now()]);
            $ulid = (string) Str::ulid();
            $db->table('tx_cdas')->insert(['ulid' => $ulid, 'tenant_id' => $deal->tenant_id, 'deal_id' => $deal->id,
                'version' => (int) $db->table('tx_cdas')->where('deal_id', $deal->id)->max('version') + 1, 'payload' => json_encode($payload),
                'status' => 'draft', 'created_by' => $by->id, 'created_at' => now(), 'updated_at' => now()]);
            app(AuditLogger::class)->record('transactions.cda.generated', $deal, metadata: ['gci_cents' => $payload['gci_cents']], severity: 'notice', label: $deal->street);

            return $ulid;
        });
    }

    public function approve(string $ulid, User $by): void
    {
        $cda = $this->find($ulid, ['draft']);
        $deal = Deal::query()->findOrFail($cda['deal_id']);
        if (! ($by->isKind(UserKind::Owner) || $by->can('transactions.cda.approve'))) {
            throw ValidationException::withMessages(['cda' => 'Approving CDAs needs the "Approve CDAs" permission.']);
        }
        $self = false;
        if ($deal->agent_user_id === $by->id) {
            // QA 30 Dec (B163): a second person approves, when there is one. A broker who sells on their own with
            // nobody else allowed to approve may approve their own CDA; it is marked as self-approved for the record.
            $others = User::query()->where('status', UserStatus::Active)->whereKeyNot($by->id)->get()
                ->filter(fn (User $u): bool => $u->isKind(UserKind::Owner) || $u->can('transactions.cda.approve'));
            if ($others->isNotEmpty() || ! $by->isKind(UserKind::Owner)) {
                throw ValidationException::withMessages(['cda' => 'You are this deal\'s agent, so someone else approves its CDA: '.($others->isNotEmpty()
                    ? $others->take(3)->map(fn (User $u): string => $u->name)->implode(', ').' can.' : 'an owner or someone with the "Approve CDAs" permission.')]);
            }
            $self = true;
        }
        DB::connection(Connections::cell())->table('tx_cdas')->where('ulid', $ulid)->update(['status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now(), 'updated_at' => now()]);
        app(AuditLogger::class)->record('transactions.cda.approved', $deal, metadata: ['cda' => $ulid, 'self_approved' => $self], severity: 'notice', label: $deal->street);
    }

    /**
     * QA 28 Dec (Story 8 #24): the title company working on this deal, from its closing place, its people and its portal
     * invitations, and the matching company in Settings › Transactions (verified or not). Null when the deal names none.
     *
     * @return array{name: string, ulid: string|null, verified: bool}|null
     */
    public static function dealTitle(Deal $deal): ?array
    {
        $db = DB::connection(Connections::cell());
        $names = collect([(string) ($deal->getAttribute('closing_place') ?? '')])
            ->merge($db->table('tx_parties')->where('deal_id', $deal->id)->where('role', 'title')->get(['name', 'company'])->flatMap(fn ($p): array => [(string) $p->company, (string) $p->name]))
            ->merge($db->table('tx_portal_access')->where('deal_id', $deal->id)->where('role', 'title')->whereNull('revoked_at')->pluck('name')->map(fn ($n): string => (string) $n))
            ->map(fn (string $n): string => trim($n))->filter()->values();
        if ($names->isEmpty()) {
            return null;
        }
        $norm = fn (string $s): string => (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($s));
        foreach ($db->table('tx_title_companies')->orderBy('name')->get() as $t) {
            $tn = $norm((string) $t->name);
            if ($tn !== '' && $names->contains(fn (string $n): bool => str_contains($norm($n), $tn) || str_contains($tn, $norm($n)))) {
                return ['name' => (string) $t->name, 'ulid' => (string) $t->ulid, 'verified' => $t->verified_at !== null];
            }
        }

        return ['name' => (string) $names->first(), 'ulid' => null, 'verified' => false];
    }

    public function send(string $ulid, string $titleUlid, User $by, string $baseUrl): void
    {
        $cda = $this->find($ulid, ['approved']);
        $db = DB::connection(Connections::cell());
        $title = $db->table('tx_title_companies')->where('ulid', $titleUlid)->first();
        if ($title === null || $title->verified_at === null) {
            throw ValidationException::withMessages(['title' => 'Send CDAs only to a title company verified by call-back.']);
        }
        // Story 8 #24: never to a company that is not on this deal.
        $dealTitle = ($deal = Deal::query()->find($cda['deal_id'])) !== null ? self::dealTitle($deal) : null;
        if ($dealTitle !== null && $dealTitle['ulid'] !== $title->ulid) {
            throw ValidationException::withMessages(['title' => 'This deal closes with '.$dealTitle['name'].'. Send the CDA to them'
                .($dealTitle['ulid'] === null || ! $dealTitle['verified'] ? ' once they are added and verified by call-back in Settings › Transactions.' : '.')]);
        }
        $token = Str::random(48);
        $db->table('tx_cdas')->where('ulid', $ulid)->update(['status' => 'sent', 'title_company_id' => $title->id, 'token_hash' => hash('sha256', $token), 'sent_at' => now(), 'updated_at' => now()]);
        $street = (string) (Deal::query()->whereKey($cda['deal_id'])->value('street') ?? '');
        Notification::route('mail', (string) $title->email)->notify(new CdaSent((string) $this->tenants->current()->name, $baseUrl.'/cda/'.$token, $street));
        app(AuditLogger::class)->record('transactions.cda.sent', metadata: ['cda' => $ulid, 'title' => $title->name], severity: 'notice');
    }

    /**
     * The title officer's view (public link); records the first view.
     *
     * @return array<string, mixed>|null
     */
    public function byToken(string $token): ?array
    {
        $db = DB::connection(Connections::cell());
        $cda = $db->table('tx_cdas')->where('token_hash', hash('sha256', $token))->whereIn('status', ['sent', 'acknowledged'])->first();
        if ($cda === null) {
            return null;
        }
        if ($cda->viewed_at === null) {
            $db->table('tx_cdas')->where('id', $cda->id)->update(['viewed_at' => now()]);
        }

        return ['version' => (int) $cda->version, 'status' => $cda->status, 'acknowledged_at' => $cda->acknowledged_at] + (array) json_decode((string) $cda->payload, true);
    }

    public function acknowledge(string $token, string $name): bool
    {
        if (mb_strlen(trim($name)) < 3) {
            throw ValidationException::withMessages(['name' => 'Type your full name to acknowledge.']);
        }

        $db = DB::connection(Connections::cell());
        $cda = $db->table('tx_cdas')->where('token_hash', hash('sha256', $token))->where('status', 'sent')->first();
        if ($cda === null) {
            return false;
        }
        $db->table('tx_cdas')->where('id', $cda->id)->update(['status' => 'acknowledged', 'acknowledged_at' => now(), 'acknowledged_by' => mb_substr(trim($name), 0, 120), 'updated_at' => now()]);
        // The CDA was approved by the broker and acknowledged by title inside RightAlly: the checklist's CDA item is done, nothing to upload.
        Item::query()->where('deal_id', (int) $cda->deal_id)->where('label', 'like', '%disbursement authorization%')->whereIn('status', ['missing', 'fix'])
            ->update(['status' => 'approved', 'submitted_at' => now(), 'reviewed_at' => now(), 'reviewed_by' => $cda->approved_by, 'fix_reason' => null]);

        return true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function forDeal(Deal $deal): array
    {
        return DB::connection(Connections::cell())->table('tx_cdas')->where('deal_id', $deal->id)->orderByDesc('version')->get()
            ->map(fn ($c): array => ['ulid' => $c->ulid, 'version' => (int) $c->version, 'status' => $c->status, 'payload' => json_decode((string) $c->payload, true),
                'sent_at' => $c->sent_at, 'viewed_at' => $c->viewed_at, 'acknowledged_at' => $c->acknowledged_at, 'acknowledged_by' => $c->acknowledged_by])->values()->all();
    }

    /**
     * @param  list<string>  $statuses
     * @return array{deal_id: int, status: string}
     */
    private function find(string $ulid, array $statuses): array
    {
        $cda = DB::connection(Connections::cell())->table('tx_cdas')->where('ulid', $ulid)->first();
        $status = $cda !== null ? (string) $cda->status : 'missing';
        if ($cda === null || ! in_array($status, $statuses, true)) {
            throw ValidationException::withMessages(['cda' => 'This CDA is '.$status.'.']);
        }

        return ['deal_id' => (int) $cda->deal_id, 'status' => $status];
    }
}
