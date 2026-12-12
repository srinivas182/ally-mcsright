<?php

declare(strict_types=1);

namespace Modules\Crm\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Modules\Crm\ContactVisibility;
use Modules\Crm\FollowUpPlans;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\FollowUpPlan;
use Modules\Crm\SmartLists;

/**
 * Dec 2026: work a whole list in one tap. Everyone on a list goes onto a follow-up plan (its texts and emails then go
 * only to people who agreed to them, in allowed hours, as the plan's own rules say), and nobody already on it twice.
 */
final class ListActionsController
{
    public const MAX = 500;

    public function enroll(Request $request, string $list, SmartLists $lists, FollowUpPlans $plans, ContactVisibility $visibility): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $filters = $lists->filtersFor($list, $user) ?? abort(404);
        $data = $request->validate(['plan' => ['required', 'string', 'size:26']]);
        $plan = FollowUpPlan::query()->where('ulid', $data['plan'])->first();
        abort_if($plan === null, 404);
        $added = 0;
        $skipped = 0;
        $lists->apply($visibility->query($user), $filters)->orderBy('id')->limit(self::MAX)->get()->each(function (Contact $c) use ($plans, $plan, $user, &$added, &$skipped): void {
            try {
                $plans->enroll($c, $plan, $user);
                $added++;
            } catch (ValidationException) {
                $skipped++; // already on it, or on hold
            }
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => $added.' added to "'.$plan->name.'"'.($skipped > 0 ? ' ('.$skipped.' already on it or paused)' : '').'.']);

        return back();
    }
}
