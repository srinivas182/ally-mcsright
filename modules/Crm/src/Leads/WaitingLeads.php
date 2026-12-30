<?php

declare(strict_types=1);

namespace Modules\Crm\Leads;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Modules\Crm\CrmAccess;
use Modules\Crm\Models\Lead;

/**
 * The number on CRM in the menu: new leads nobody has answered yet. A broker (or anyone who manages the CRM) sees every
 * one in the brokerage, including leads up for grabs and waiting for review; an agent sees the leads given to them and the ones offered
 * to them to grab. Counted at most every 30 seconds per person.
 */
final class WaitingLeads
{
    public const WAITING = ['new', 'assigned'];

    public static function count(User $user): int
    {
        return (int) Cache::remember('crm-waiting-leads:'.$user->tenant_id.':'.$user->id, 30, function () use ($user): int {
            if (CrmAccess::manager($user)) {
                // QA 30 Dec (B173): leads in the pond that nobody has answered are waiting too.
                return Lead::query()->where(fn ($q) => $q->whereIn('status', [...self::WAITING, 'offered', 'needs_review'])
                    ->orWhere(fn ($p) => $p->where('status', 'pond')->whereNull('responded_at')))->count();
            }

            return Lead::query()->where(fn ($q) => $q->where('assigned_user_id', $user->id)->whereIn('status', self::WAITING))
                ->orWhere(fn ($q) => $q->where('status', 'offered')->whereJsonContains('offered_to', $user->id))->count();
        });
    }
}
