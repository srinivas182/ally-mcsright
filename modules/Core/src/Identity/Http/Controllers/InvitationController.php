<?php

declare(strict_types=1);

namespace Modules\Core\Identity\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Identity\Actions\AcceptInvitation;
use Modules\Core\Identity\Actions\ManageInvitations;
use Modules\Core\Identity\Auth\LandingPage;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Tenancy\TenantContext;

/**
 * Accepting an invitation on the tenant's own address (the token only resolves there).
 */
final class InvitationController
{
    public function show(string $token, ManageInvitations $invitations, TenantContext $tenants): Response
    {
        $invitation = $invitations->findOpen($token);

        if ($invitation === null) {
            return Inertia::render('auth/invitation-invalid', ['tenantName' => $tenants->current()->name]);
        }

        return Inertia::render('auth/accept-invitation', [
            'token' => $token,
            'email' => $invitation->email,
            'firstName' => $invitation->first_name,
            'lastName' => $invitation->last_name,
            'tenantName' => $tenants->current()->name,
            'kind' => $invitation->kind->label(),
            // QA 17 Dec (B025): who is signed in on this browser now, so the page can say they will be signed out.
            'signedInAs' => Auth::guard('web')->user()?->name,
        ]);
    }

    public function accept(Request $request, string $token, ManageInvitations $invitations, AcceptInvitation $accept): RedirectResponse
    {
        $invitation = $invitations->findOpen($token);

        if ($invitation === null) {
            return redirect('/invitations/'.$token);
        }

        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:80'],
            'last_name' => ['required', 'string', 'max:80'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ], ['first_name.required' => 'Type your first name.', 'last_name.required' => 'Type your last name.',
            'password.required' => 'Choose a password (at least 8 characters).', 'password.confirmed' => 'The two passwords are not the same. Type it again in both boxes.']);

        $user = $accept->handle($invitation, $data['first_name'], $data['last_name'], $data['password']);

        if (Auth::guard('web')->check()) { // QA 17 Dec (B025): the owner (or anyone) signed in here is signed out first
            Auth::guard('web')->logout();
            $request->session()->invalidate();
        }
        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        // MK2: a new owner starts on "Get set up" (Billing's onboarding page) when it is installed.
        return redirect($user->isKind(UserKind::Owner) && Route::has('setup') ? '/setup' : LandingPage::for($user));
    }
}
