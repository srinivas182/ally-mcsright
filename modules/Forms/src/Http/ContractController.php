<?php

declare(strict_types=1);

namespace Modules\Forms\Http;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Forms\Contracts\BrokerReview;
use Modules\Forms\Contracts\ContractInterview;
use Modules\Forms\Contracts\FormsMissingMail;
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
            'guide' => ContractInterview::guide($deal), // Dec 2026: where this state's forms come from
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

    /** QA 16 Dec (Lakshmi B043): the agent tells the broker which forms are missing (whoever manages forms is told). */
    public function askForForms(Request $request, Deal $deal): RedirectResponse
    {
        $user = self::user($request);
        abort_unless($deal->agent_user_id === $user->id || $deal->agent_user_id === $user->assisted_user_id || Templates::manages($user), 403);
        abort_unless(ContractInterview::supports($deal), 404);
        $forms = array_values(array_map(fn (array $f): string => (string) $f['name'], array_filter($this->interview->summary($deal)['forms'], fn (array $f): bool => $f['template'] === null && ! $f['optional'])));
        if ($forms === []) {
            Inertia::flash('toast', ['type' => 'success', 'message' => 'All the forms are in the brokerage\'s forms now.']);

            return back();
        }
        $sent = 0;
        foreach (User::query()->where('status', UserStatus::Active)->whereKeyNot($user->id)->limit(500)->get() as $u) {
            if (Templates::manages($u)) {
                rescue(fn () => $u->notify(new FormsMissingMail($user->name, (string) $deal->street, $forms, ContractInterview::guide($deal))), null, true);
                $sent++;
            }
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $sent > 0 ? 'Your broker has been told which forms to add. Your answers are saved.'
            : 'Nobody at your brokerage manages forms yet. Please tell your broker.']);

        return back();
    }

    /** CA3: the agent sends the contract to the broker. */
    public function toBroker(Request $request, string $packet, BrokerReview $review): RedirectResponse
    {
        $review->send($packet, self::user($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Sent to your broker. You get a notice when they answer.']);

        return back();
    }

    /** CA3: the broker approves the contract or sends it back with a note. */
    public function decide(Request $request, string $packet, BrokerReview $review): RedirectResponse
    {
        $data = $request->validate(['approve' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:1000']]);
        $review->decide($packet, (bool) $data['approve'], $data['note'] ?? null, self::user($request));

        return back();
    }

    /** CA3: the broker switches "Contracts go to the broker first" on or off. */
    public function setting(Request $request): RedirectResponse
    {
        BrokerReview::set((bool) $request->validate(['on' => ['required', 'boolean']])['on'], self::user($request));

        return back();
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
