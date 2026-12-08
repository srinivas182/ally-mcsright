<?php

declare(strict_types=1);

namespace Modules\Billing;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Models\Tenant;

/**
 * Owner's request (Dec 2026): when a brokerage's monthly share from its agents' seats first reaches half, all, then
 * twice its RightAlly fee, the owner (owners only) gets a congratulation email from Sunil and a pop-up in the back
 * office. Each milestone once, from money actually received (the monthly statement); never a "you dropped below".
 * Reaching several at once sends only the highest.
 */
final class PartnerMilestones
{
    public const STEPS = [50, 100, 200];

    /** After a month's statement: records and announces newly reached milestones. Returns the one announced, if any. */
    public function check(Tenant $tenant, string $month): ?int
    {
        $db = DB::connection(Connections::control());
        $s = $db->table('billing_partner_statements')->where('tenant_id', $tenant->id)->where('month', $month)->first();
        $sub = $db->table('billing_tenant_subscriptions')->where('tenant_id', $tenant->id)->whereIn('status', ['active', 'grace'])->orderByDesc('id')->first();
        if ($s === null || $sub === null) {
            return null;
        }
        $fee = $sub->interval === 'year' ? intdiv((int) $sub->price_cents, 12) : (int) $sub->price_cents;
        $share = (int) $s->commission_cents + (int) $s->markup_cents + (int) $s->adjustments_cents; // this month's own share, not carried money
        if ($fee <= 0 || $share <= 0) {
            return null;
        }
        $had = $db->table('billing_partner_milestones')->where('tenant_id', $tenant->id)->pluck('milestone')->map(fn ($m): int => (int) $m)->all();
        $new = array_values(array_filter(self::STEPS, fn (int $m): bool => $share * 100 >= $fee * $m && ! in_array($m, $had, true)));
        if ($new === []) {
            return null;
        }
        $top = max($new);
        foreach ($new as $m) {
            $db->table('billing_partner_milestones')->insert(['tenant_id' => $tenant->id, 'milestone' => $m, 'month' => $month, 'paying_agents' => (int) $s->paying_agents,
                'share_cents' => $share, 'fee_cents' => $fee, 'seen_at' => $m === $top ? null : now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach (User::query()->where('kind', UserKind::Owner)->where('status', UserStatus::Active)->get() as $owner) {
            $owner->notify(new MilestoneMail($top, (string) $tenant->name, $share, $fee, (int) $s->paying_agents, $month));
        }
        $db->table('billing_partner_milestones')->where('tenant_id', $tenant->id)->where('milestone', $top)->update(['emailed_at' => now()]);

        return $top;
    }

    /**
     * The pop-up the owner hasn't closed yet (the current brokerage).
     *
     * @return array{id: int, milestone: int, share_cents: int, fee_cents: int, agents: int, month: string}|null
     */
    public static function pending(int $tenantId): ?array
    {
        $m = DB::connection(Connections::control())->table('billing_partner_milestones')->where('tenant_id', $tenantId)->whereNull('seen_at')->orderByDesc('milestone')->first();

        return $m === null ? null : ['id' => (int) $m->id, 'milestone' => (int) $m->milestone, 'share_cents' => (int) $m->share_cents, 'fee_cents' => (int) $m->fee_cents,
            'agents' => (int) $m->paying_agents, 'month' => (string) $m->month];
    }

    public static function seen(int $tenantId, int $id): void
    {
        DB::connection(Connections::control())->table('billing_partner_milestones')->where('tenant_id', $tenantId)->where('id', $id)->update(['seen_at' => now(), 'updated_at' => now()]);
    }

    /** "Your agents now cover half your RightAlly bill" and the like: one headline for the email and the pop-up. */
    public static function headline(int $milestone, int $share, int $fee): string
    {
        return match ($milestone) {
            50 => 'Your agents now cover half your RightAlly bill',
            100 => 'Your RightAlly bill is now $0',
            default => 'Your agents now pay you about '.self::usd($share - $fee).' a month',
        };
    }

    public static function usd(int $cents): string
    {
        return '$'.number_format(intdiv(max(0, $cents) + 50, 100));
    }
}
