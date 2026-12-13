<?php

declare(strict_types=1);

namespace Modules\Sites\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Crm\Models\Contact;
use Modules\Sites\Models\Site;
use Modules\Sites\Visitors\SearchInvite;
use Modules\Sites\Visitors\Visitors;

/** Dec 2026 (owner's request): "Invite to my home search" from a contact, and the link that signs them in. */
final class SearchInviteController
{
    public function __construct(private readonly SearchInvite $invites) {}

    /** From the contact page: email the invitation, or just get the link to text it. */
    public function create(Request $request, Contact $contact): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $data = $request->validate(['send' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:600']]);
        $link = $data['send'] ? $this->invites->send($contact, $user, (string) ($data['note'] ?? '')) : $this->invites->link($contact, $user);

        return response()->json(['link' => $link, 'sent' => (bool) $data['send']]);
    }

    /** The link in the email: a moment's page that signs this browser in, then opens the home search. */
    public function open(string $token): Response
    {
        return response()->view('sites::invite', ['token' => $token])->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function accept(Request $request, Visitors $visitors): JsonResponse
    {
        $site = Site::query()->where('kind', 'brokerage')->where('status', 'live')->first();
        abort_if($site === null, 404);
        abort_unless(RateLimiter::attempt('site-invite:'.$request->ip(), 20, fn (): bool => true), 429);
        $done = $this->invites->accept($site, (string) $request->input('token', ''), (string) $request->input('vid', ''));
        if ($done === null) {
            return response()->json(['message' => 'This link has expired or isn\'t right. Sign in with your email instead, or ask your agent for a new link.'], 422);
        }
        $v = $done['visitor'];

        return response()->json(['token' => $visitors->token($v), 'name' => $v->name, 'email' => $v->email, 'favourites' => $visitors->favourites($v), 'to' => $done['to']]);
    }
}
