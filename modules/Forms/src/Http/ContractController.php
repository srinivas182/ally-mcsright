<?php

declare(strict_types=1);

namespace Modules\Forms\Http;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Forms\Contracts\ContractInterview;
use Modules\Forms\Templates;
use Modules\Transactions\Models\Deal;

/**
 * CA1 (Dec 2026): Deal → "Write the contract". One plain question at a time, then a summary to check, then the
 * contract packet filled from the answers. Nothing is sent from here.
 */
final class ContractController
{
    public function __construct(private readonly ContractInterview $interview) {}

    public function show(Request $request, Deal $deal): Response
    {
        $user = self::user($request);
        abort_unless(Templates::manages($user) || $deal->agent_user_id === $user->id || $deal->agent_user_id === $user->assisted_user_id, 403);

        return Inertia::render('forms/contract', [
            'deal' => ['ulid' => $deal->ulid, 'street' => $deal->street, 'city' => $deal->city, 'state' => $deal->state_code],
            'supported' => ContractInterview::supports($deal),
            'manages' => Templates::manages($user),
            'interview' => ContractInterview::supports($deal) ? $this->interview->state($deal) : null,
            'summary' => ContractInterview::supports($deal) ? $this->interview->summary($deal) : null,
        ]);
    }

    public function answer(Request $request, Deal $deal): RedirectResponse
    {
        $data = $request->validate(['key' => ['required', 'string', 'max:40'], 'value' => ['nullable'], 'later' => ['nullable', 'boolean']]);
        $this->interview->answer($deal, $data['key'], $data['value'] ?? null, (bool) ($data['later'] ?? false), self::user($request));

        return back();
    }

    public function prepare(Request $request, Deal $deal): RedirectResponse
    {
        $ulid = $this->interview->prepare($deal, self::user($request));

        return redirect("/forms/packets/{$ulid}");
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
