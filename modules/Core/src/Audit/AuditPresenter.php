<?php

declare(strict_types=1);

namespace Modules\Core\Audit;

use App\Models\User;

/**
 * Short readable lines for audit events (the full plain-English activity view comes in part 2).
 */
final class AuditPresenter
{
    private const VERBS = [
        'core.auth.signed_in' => 'signed in',
        'core.auth.sign_in_failed' => 'failed sign-in',
        'core.auth.locked_out' => 'locked out after failed sign-ins',
        'core.impersonation.started' => 'started viewing as',
        'core.impersonation.stopped' => 'stopped viewing as',
        'core.user.created' => 'added user',
        'core.user.updated' => 'changed user',
        'core.role.saved' => 'saved role',
        'core.role.granted' => 'gave a role to',
        'core.role.revoked' => 'removed a role from',
        'crm.contact.created' => 'added contact',
        'crm.contact.updated' => 'changed contact',
        'crm.contact.deleted' => 'deleted contact',
        'crm.contact.viewed' => 'viewed contact',
        'crm.task.created' => 'created task',
        'crm.task.updated' => 'changed task',
        'crm.task.deleted' => 'deleted task',
    ];

    private const AUTOMATIONS = [
        'lead_pond' => 'Lead pond', 'follow_up_plan' => 'Follow-up plan', 'nightly_intelligence' => 'Nightly intelligence', 'ai_assistant' => 'AI assistant',
    ];

    /** QA 24 Dec (Dinakar BUG-075): the words people see instead of database column names. */
    private const LABELS = ['first_name' => 'first name', 'last_name' => 'last name', 'company_name' => 'company', 'emails' => 'emails',
        'primary_email' => 'email', 'primary_phone' => 'phone', 'phones' => 'phones', 'address_line1' => 'address', 'address_line2' => 'address (line 2)',
        'zip' => 'ZIP code', 'origin' => 'how they came in', 'source' => 'lead source', 'source_detail' => 'lead source detail',
        'lifecycle' => 'stage', 'owner_user_id' => 'agent', 'team_id' => 'team', 'office_id' => 'office', 'created_by' => 'added by',
        'pipeline_id' => 'pipeline', 'stage_id' => 'pipeline stage', 'stage_changed_at' => 'stage changed on', 'merged_into_id' => 'merged into',
        'import_id' => 'import', 'rhythm' => 'keep-in-touch rhythm', 'closed_on' => 'closed on', 'owner_assigned_at' => 'agent given on',
        'in_pond_since' => 'in the shared pool since', 'assignee_user_id' => 'assigned to', 'user_id' => 'person', 'due_at' => 'due',
        'completed_at' => 'done on', 'email_verified_at' => 'email checked on', 'two_factor_confirmed_at' => 'two-step sign-in on'];

    /** A plain label for a field: the known word, or the column name with underscores and an "_id" ending taken off. */
    public static function label(string $field): string
    {
        return self::LABELS[$field] ?? str_replace('_', ' ', (string) preg_replace('/_(id|at)$/', '', $field));
    }

    /**
     * Changes keyed by plain labels, with people's names in place of user ids (BUG-075).
     *
     * @param  array<string, mixed>|null  $changes
     * @return array<string, mixed>|null
     */
    private static function plainChanges(?array $changes): ?array
    {
        if ($changes === null) {
            return null;
        }
        $ids = [];
        foreach ($changes as $field => $c) {
            if (str_ends_with($field, 'user_id') || $field === 'created_by') {
                foreach (is_array($c) ? [$c['old'] ?? null, $c['new'] ?? null] : [] as $v) {
                    if (is_numeric($v)) {
                        $ids[] = (int) $v;
                    }
                }
            }
        }
        $names = $ids === [] ? [] : User::query()->whereIn('id', array_unique($ids))->get()->mapWithKeys(fn (User $u): array => [$u->id => $u->name])->all();
        $out = [];
        foreach ($changes as $field => $c) {
            if (is_array($c) && (str_ends_with($field, 'user_id') || $field === 'created_by')) {
                $c = array_map(fn (mixed $v): mixed => is_numeric($v) ? ($names[(int) $v] ?? 'someone who has left') : $v, $c);
            }
            $out[self::label($field)] = $c;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public static function row(AuditEvent $e): array
    {
        $who = $e->automation !== null
            ? (self::AUTOMATIONS[$e->automation] ?? $e->automation).' (automatic)'
            : ($e->actor_name ?? ($e->actor_type === 'system' ? 'RightAlly' : 'Someone'));
        if ($e->impersonator_name !== null) {
            $who .= ' — by '.$e->impersonator_name;
        }

        $verb = self::VERBS[$e->action] ?? (str_starts_with($e->action, 'crm.consent.') ? 'changed consent ('.str_replace(['crm.consent.', '_'], ['', ' '], $e->action).')' : $e->action);

        return [
            'ulid' => $e->ulid, 'at' => $e->occurred_at->toIso8601String(), 'who' => $who, 'what' => $verb,
            'subject' => $e->subject_label, 'subject_type' => $e->subject_type, 'severity' => $e->severity,
            'fields' => $e->changes !== null ? array_values(array_unique(array_map(fn (string $f): string => self::label($f), array_keys($e->changes)))) : [],
            'changes' => self::plainChanges($e->changes), 'metadata' => $e->metadata,
            'ip' => $e->ip, 'action' => $e->action, 'seq' => $e->chain_seq,
        ];
    }
}
