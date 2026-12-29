<?php

declare(strict_types=1);

namespace Modules\Roster;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Core\Notices\Notices;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\TenantContext;

/**
 * Agent self-service updates (specs/roster/01, addition 7): an agent submits a renewed licence, E&O or
 * membership with the document; it takes effect only when the brokerage approves.
 */
final class UpdateRequests
{
    public function __construct(private readonly TenantContext $tenants, private readonly Roster $roster) {}

    /**
     * @param  array{state_code?: string|null, number?: string|null, issuer?: string|null, coverage_cents?: int|null, expires_on?: string|null}  $data
     */
    public function submit(User $agent, string $kind, array $data, UploadedFile $document): string
    {
        if (! in_array($kind, Roster::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => 'Choose what you are updating.']);
        }
        $docUlid = $this->roster->uploadAs($agent, $kind === 'eo' ? 'eo_certificate' : ($kind === 'licence' ? 'licence_copy' : 'other'), $document);
        $ulid = (string) Str::ulid();
        DB::connection(Connections::cell())->table('roster_requests')->insert(['ulid' => $ulid, 'tenant_id' => $this->tenants->id(), 'user_id' => $agent->id, 'kind' => $kind,
            'data' => json_encode($data), 'document_id' => DB::connection(Connections::cell())->table('roster_documents')->where('ulid', $docUlid)->value('id'),
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        app(AuditLogger::class)->record('roster.request.submitted', $agent, metadata: ['kind' => $kind], label: $agent->name);
        // QA 28 Dec (#20): the people who approve it hear about it, with a link to the agent's page.
        $what = match ($kind) {
            'licence' => 'license', 'eo' => 'E&O insurance', 'mls' => 'MLS membership', default => 'association membership'
        };
        User::query()->whereIn('kind', [UserKind::Owner, UserKind::Staff])->where('status', UserStatus::Active)->where('id', '!=', $agent->id)->get()
            ->filter(fn (User $u): bool => Roster::manages($u))
            ->each(fn (User $u) => app(Notices::class)->add($u, 'roster_request', $agent->name.' sent a new '.$what.' to approve',
                'Check the document and approve it, or reject it with a reason.', '/roster/'.$agent->ulid));

        return $ulid;
    }

    public function decide(string $ulid, bool $approve, ?string $note, User $by): void
    {
        $db = DB::connection(Connections::cell());
        $request = $db->table('roster_requests')->where('ulid', $ulid)->where('status', 'pending')->first();
        if ($request === null) {
            throw ValidationException::withMessages(['request' => 'This update has already been decided.']);
        }
        if (! $approve && mb_strlen(trim((string) $note)) < 5) {
            throw ValidationException::withMessages(['note' => 'Tell the agent why (they will see this).']);
        }
        $agent = User::query()->findOrFail((int) $request->user_id);
        if ($approve) {
            try {
                $this->roster->add($agent, (string) $request->kind, (array) json_decode((string) $request->data, true), $by);
            } catch (ValidationException $e) {
                // QA 28 Dec (N026): say why it could not be filed, next to the update, instead of nothing happening.
                throw ValidationException::withMessages(['request' => 'This update could not be approved: '.lcfirst((string) collect($e->errors())->flatten()->first())
                    .' Reject it with that reason, so the agent can send it again.']);
            }
        }
        $db->table('roster_requests')->where('id', $request->id)->update(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $by->id,
            'decision_note' => $note !== null ? mb_substr(trim($note), 0, 300) : null, 'updated_at' => now()]);
        $agent->notify(new UpdateDecided((string) $request->kind, $approve, $note));
        app(AuditLogger::class)->record('roster.request.'.($approve ? 'approved' : 'rejected'), $agent, metadata: ['kind' => $request->kind, 'note' => $note], severity: 'notice', label: $agent->name);
    }

    /**
     * The agent's last updates, whatever happened to them: Waiting, Approved or Rejected (with the reason).
     *
     * @return list<array{ulid: string, kind: string, detail: string, sent_on: string, expires_on: string|null, status: string, note: string|null, document: string|null}>
     */
    public function recent(int $userId): array
    {
        $db = DB::connection(Connections::cell());

        return array_values($db->table('roster_requests')->where('user_id', $userId)->orderByDesc('id')->limit(12)->get()->map(function ($r) use ($db): array {
            $d = (array) json_decode((string) $r->data, true);
            $detail = trim(implode(' ', array_filter([(string) ($d['state_code'] ?? ''), (string) ($d['number'] ?? ''), (string) ($d['issuer'] ?? '')])));

            return ['ulid' => (string) $r->ulid, 'kind' => (string) $r->kind, 'detail' => $detail, 'sent_on' => substr((string) $r->created_at, 0, 10),
                'expires_on' => isset($d['expires_on']) && $d['expires_on'] !== '' ? substr((string) $d['expires_on'], 0, 10) : null,
                'status' => match ((string) $r->status) {
                    'approved' => 'Approved', 'rejected' => 'Rejected', default => 'Waiting for approval'
                }, 'note' => $r->decision_note !== null ? (string) $r->decision_note : null,
                'document' => $r->document_id !== null ? (string) ($db->table('roster_documents')->where('id', $r->document_id)->value('ulid') ?? '') ?: null : null];
        })->all());
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function pending(?int $userId = null): array
    {
        $q = DB::connection(Connections::cell())->table('roster_requests')->where('status', 'pending')->orderBy('id');
        if ($userId !== null) {
            $q->where('user_id', $userId);
        }

        return array_values($q->get()->map(fn ($r): array => ['ulid' => $r->ulid, 'agent' => User::query()->find((int) $r->user_id)?->name, 'kind' => $r->kind,
            'data' => json_decode((string) $r->data, true), 'document' => DB::connection(Connections::cell())->table('roster_documents')->where('id', $r->document_id)->value('ulid'),
            'submitted_at' => (string) $r->created_at])->all());
    }
}
