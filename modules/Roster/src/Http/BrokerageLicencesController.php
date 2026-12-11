<?php

declare(strict_types=1);

namespace Modules\Roster\Http;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Billing\Http\SignupController;
use Modules\Billing\PaymentSettings;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use Modules\Roster\Brokerage\BrokerageLicences;

/**
 * LV2: Settings › Licences (owners): the brokerage's licences, what the state's records say, and adding or removing
 * one. HQ › Brokerages › a brokerage: HQ marks a licence as checked by hand with the state.
 */
final class BrokerageLicencesController
{
    /**
     * The states RightAlly works in, by name.
     *
     * @return array<string, string>
     */
    private static function states(): array
    {
        return class_exists(SignupController::class) ? SignupController::boardsAndStates()['signupStates'] : [];
    }

    public function index(Request $request, BrokerageLicences $licences): Response
    {
        self::owner($request->user());

        return Inertia::render('settings/licences', ['licences' => $licences->all(), 'states' => self::states(), 'mayPublish' => $licences->mayPublish(), 'siteMode' => $licences->siteMode()]);
    }

    public function add(Request $request, BrokerageLicences $licences): RedirectResponse
    {
        $user = self::owner($request->user());
        $states = self::states();
        $data = $request->validate(['state' => ['required', 'string', 'size:2'], 'number' => ['required', 'string', 'max:40'], 'new' => ['nullable', 'boolean']],
            ['state.*' => 'Choose the state.', 'number.*' => 'Type the license number.']);
        $state = strtoupper((string) $data['state']);
        if (! isset($states[$state])) {
            return back()->withErrors(['state' => 'Choose one of the states we work in.']);
        }
        $testMode = class_exists(PaymentSettings::class) && app(PaymentSettings::class)->summary()['mode'] === 'test';
        $status = $licences->add($state, $states[$state], (string) $data['number'], $user->name, (bool) ($data['new'] ?? false), $testMode, $user);
        $agents = in_array($status, ['active', 'test'], true) ? (int) ($licences->preview($state, $states[$state], (string) $data['number'], (string) $user->name)['agents'] ?? 0) : 0;
        Inertia::flash('toast', ['type' => in_array($status, ['active', 'test'], true) ? 'success' : 'info', 'message' => match ($status) {
            'active', 'test' => "Your {$states[$state]} license is active. You can now add MLS boards in {$states[$state]}.".($agents > 0 ? " {$agents} agents licensed under it now have pages on your website (Our agents)." : ''),
            'expired', 'inactive' => "Saved. The state's records show this license as {$status}: renew it to add MLS boards in {$states[$state]}.",
            'new' => 'Saved. We will check this new license with the state and let you know.',
            default => 'Saved. We will check this license with the state by hand.',
        }]);

        return back();
    }

    /** Owner's request (11 Dec 2026): what adding this license would do, shown before it is added. */
    public function check(Request $request, BrokerageLicences $licences): JsonResponse
    {
        $user = self::owner($request->user());
        $states = self::states();
        $data = $request->validate(['state' => ['required', 'string', 'size:2'], 'number' => ['required', 'string', 'max:40']]);
        $state = strtoupper((string) $data['state']);
        abort_unless(isset($states[$state]), 422);

        return response()->json($licences->preview($state, $states[$state], (string) $data['number'], (string) $user->name))->header('Cache-Control', 'no-store');
    }

    public function remove(Request $request, int $licence, BrokerageLicences $licences): RedirectResponse
    {
        $licences->remove($licence, self::owner($request->user()));

        return back();
    }

    /** HQ: a licence checked by hand with the state. */
    public function hqVerify(Request $request, Tenant $tenant, int $licence, TenantContext $tenants): RedirectResponse
    {
        $by = $request->user() ?? abort(403);
        $tenants->runAs($tenant, fn () => app(BrokerageLicences::class)->hqVerify($licence, $by));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Marked as checked with the state.']);

        return back();
    }

    private static function owner(?User $user): User
    {
        abort_unless($user !== null && $user->isKind(UserKind::Owner), 403, 'Only owners manage the brokerage licenses.');

        return $user;
    }
}
