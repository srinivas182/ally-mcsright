<?php

declare(strict_types=1);

namespace Modules\Crm\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\Crm\Connect\SyncRules;

/** Owner's request (Dec 2026): the broker's rule for agents' own CRMs (saved from the Apps page). */
final class SyncRulesController
{
    public function save(Request $request, SyncRules $rules): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $data = $request->validate(['agents_may_connect' => ['required', 'boolean'], 'what_syncs' => ['required', 'in:'.implode(',', array_keys(SyncRules::CHOICES))]]);
        $rules->save((bool) $data['agents_may_connect'], (string) $data['what_syncs'], $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Saved. New clients from agents\' own CRMs follow this rule.']);

        return back();
    }
}
