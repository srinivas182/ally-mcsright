<?php

declare(strict_types=1);

namespace Modules\Insights\Http;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\Insights\DashboardNumbers;

/** UX2: "Your numbers" on the dashboard: add, change, remove and order a person's own numbers, and preview one. */
final class DashboardNumbersController
{
    public function __construct(private readonly DashboardNumbers $numbers) {}

    public function preview(Request $request): JsonResponse
    {
        $user = self::user($request);
        // The agent is checked against who the viewer may see when the number is worked out.
        $agent = is_string($request->query('agent')) && $request->query('agent') !== '' ? User::query()->where('ulid', $request->query('agent'))->value('id') : null;

        return response()->json(['tile' => $this->numbers->tile($user, $request->only(['measure', 'period', 'whose', 'show', 'goal']) + ['user_id' => $user->id, 'agent_id' => $agent])]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->numbers->save(self::user($request), null, self::input($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Added to your dashboard.']);

        return back();
    }

    public function update(Request $request, int $number): RedirectResponse
    {
        $this->numbers->save(self::user($request), $number, self::input($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Number changed.']);

        return back();
    }

    public function destroy(Request $request, int $number): RedirectResponse
    {
        $this->numbers->remove(self::user($request), $number);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Taken off your dashboard.']);

        return back();
    }

    public function order(Request $request): RedirectResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'max:12'], 'ids.*' => ['integer']])['ids'];
        $this->numbers->order(self::user($request), array_values(array_map('intval', $ids)));

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private static function input(Request $request): array
    {
        return $request->validate(['measure' => ['required', 'string', 'max:40'], 'period' => ['required', 'string', 'max:10'], 'whose' => ['nullable', 'string', 'max:10'],
            'agent' => ['nullable', 'string', 'max:30'], 'goal' => ['nullable', 'numeric', 'min:0', 'max:999999999'], 'show' => ['nullable', 'string', 'max:10'],
            'seen_by' => ['nullable', 'string', 'max:10']]);
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
