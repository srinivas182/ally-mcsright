<?php

declare(strict_types=1);

namespace Modules\Network\Http;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\ContactVisibility;
use Modules\Crm\CrmAccess;
use Modules\Crm\Models\Contact;
use Modules\Network\OutsideReferrals;
use Modules\Network\Profiles;

/** "Send a referral" to any agent, approved by the broker first (owner's request, Dec 2026). */
final class OutsideReferralController
{
    public function index(Request $request, OutsideReferrals $referrals, Profiles $profiles, ContactVisibility $visibility): Response
    {
        $user = self::user($request);
        $contact = is_string($request->query('contact')) ? Contact::query()->where('ulid', $request->query('contact'))->first() : null;
        $contact = $contact instanceof Contact && $visibility->canSee($user, $contact) ? $contact : null;

        return Inertia::render('network/outside', [
            'referrals' => $referrals->forUser($user),
            'isBroker' => CrmAccess::manager($user),
            'fee' => $profiles->brokerage()['default_fee_percent'],
            'contact' => $contact !== null ? ['ulid' => (string) $contact->ulid, 'name' => (string) $contact->name] : null,
            'statuses' => OutsideReferrals::STATUSES,
        ]);
    }

    public function store(Request $request, OutsideReferrals $referrals): RedirectResponse
    {
        $data = $request->validate([
            'contact' => ['nullable', 'string', 'size:26'], 'client_name' => ['required', 'string', 'max:120'], 'side' => ['required', 'in:buyer,seller'],
            'area' => ['required', 'string', 'max:120'], 'needs' => ['nullable', 'string', 'max:600'], 'to_name' => ['required', 'string', 'max:120'],
            'to_brokerage' => ['required', 'string', 'max:160'], 'to_state' => ['nullable', 'string', 'size:2'], 'to_licence' => ['nullable', 'string', 'max:40'],
            'to_email' => ['nullable', 'email:rfc', 'max:190'], 'to_phone' => ['nullable', 'string', 'max:30'], 'fee_percent' => ['nullable', 'numeric'],
            'client_agreed' => ['accepted'],
        ], ['client_agreed.accepted' => 'Tick that your client agreed to you passing on their details.']);
        $str = fn (string $k): ?string => isset($data[$k]) && $data[$k] !== '' ? (string) $data[$k] : null;
        $referrals->send(self::user($request), ['contact' => $str('contact'), 'client_name' => (string) $data['client_name'], 'side' => (string) $data['side'],
            'area' => (string) $data['area'], 'needs' => $str('needs'), 'to_name' => (string) $data['to_name'], 'to_brokerage' => (string) $data['to_brokerage'],
            'to_state' => $str('to_state'), 'to_licence' => $str('to_licence'), 'to_email' => $str('to_email'), 'to_phone' => $str('to_phone'),
            'fee_percent' => $str('fee_percent'), 'client_agreed' => true]);
        Inertia::flash('toast', ['type' => 'success', 'message' => CrmAccess::manager(self::user($request))
            ? 'Referral saved. Approve it below to pass it on.' : 'Sent to your broker for approval. We\'ll tell you when they decide.']);

        return redirect('/network/outside');
    }

    public function decide(Request $request, string $referral, OutsideReferrals $referrals): RedirectResponse
    {
        $data = $request->validate(['approve' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:500']]);
        $referrals->decide(self::user($request), $referral, (bool) $data['approve'], $data['note'] ?? null);
        Inertia::flash('toast', ['type' => 'success', 'message' => $data['approve'] ? 'Approved. The agent can pass it on now.' : 'Declined. The agent has been told.']);

        return back();
    }

    public function update(Request $request, string $referral, OutsideReferrals $referrals): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', 'in:under_contract,closed,fell_through']]);
        $referrals->update(self::user($request), $referral, (string) $data['status']);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Updated.']);

        return back();
    }

    public function fee(Request $request, string $referral, OutsideReferrals $referrals): RedirectResponse
    {
        $referrals->feeReceived(self::user($request), $referral);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Marked as paid.']);

        return back();
    }

    /** The referral agreement, ready to print or save as PDF. */
    public function agreement(Request $request, string $referral, OutsideReferrals $referrals): HttpResponse
    {
        return response()->view('network::agreement', ['a' => $referrals->agreement(self::user($request), $referral)])->header('Cache-Control', 'no-store');
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
