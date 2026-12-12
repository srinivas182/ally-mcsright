<?php

declare(strict_types=1);

namespace Modules\Crm\Connect;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\TenantContext;
use Modules\Crm\CrmAccess;

/**
 * Owner's request (Dec 2026): what an agent's own CRM brings into RightAlly, set by the broker.
 *
 * - agents_may_connect: whether agents may link their own CRM at all.
 * - what_syncs: everything; only clients under contract and later (the default for new brokerages: what the broker
 *   needs for compliance and commission, while the agent's sphere stays theirs); or only closed deals.
 *
 * Applies to an agent's own connection, to people not brought over before. The brokerage's own connections, and
 * people already here, are not affected.
 */
final class SyncRules
{
    public const CHOICES = ['everything' => 'Everything: all their contacts', 'under_contract' => 'Clients under contract and later', 'closed' => 'Closed deals only'];

    /** Stages (in any CRM's words) that mean the deal is closed. */
    private const CLOSED = '/\b(closed|sold|past (client|customer)|settled|funded)\b/i';

    /** Stages that mean under contract (or pending). */
    private const UNDER_CONTRACT = '/\b(under contract|pending|in escrow|escrow|contract|option period|backup offer|accepted offer)\b/i';

    public function __construct(private readonly TenantContext $tenants) {}

    /** @return array{agents_may_connect: bool, what_syncs: string} */
    public function get(): array
    {
        $row = DB::connection(Connections::cell())->table('crm_sync_rules')->where('tenant_id', $this->tenants->id())->first();

        return ['agents_may_connect' => $row === null || (bool) $row->agents_may_connect,
            'what_syncs' => $row !== null && isset(self::CHOICES[$row->what_syncs]) ? (string) $row->what_syncs : 'under_contract'];
    }

    public function save(bool $agentsMayConnect, string $whatSyncs, User $by): void
    {
        abort_unless(CrmAccess::manager($by), 403);
        if (! isset(self::CHOICES[$whatSyncs])) {
            throw ValidationException::withMessages(['what_syncs' => 'Choose what comes over.']);
        }
        DB::connection(Connections::cell())->table('crm_sync_rules')->updateOrInsert(['tenant_id' => $this->tenants->id()],
            ['agents_may_connect' => $agentsMayConnect, 'what_syncs' => $whatSyncs, 'updated_by' => $by->id, 'updated_at' => now(), 'created_at' => now()]);
        app(AuditLogger::class)->record('crm.sync_rules.saved', metadata: ['agents_may_connect' => $agentsMayConnect, 'what_syncs' => $whatSyncs], severity: 'notice');
    }

    /** Whether a person at this stage (in the other CRM's words) comes over from an agent's own CRM. */
    public function allows(?string $stage): bool
    {
        $rule = $this->get()['what_syncs'];
        $stage = (string) $stage;

        return match ($rule) {
            'everything' => true,
            'closed' => preg_match(self::CLOSED, $stage) === 1,
            default => preg_match(self::CLOSED, $stage) === 1 || preg_match(self::UNDER_CONTRACT, $stage) === 1,
        };
    }
}
