<?php

declare(strict_types=1);

namespace Modules\Core\Identity\Http\Controllers;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController;
use Laravel\Fortify\Http\Requests\SendPasswordResetLinkRequest;
use Modules\Core\Identity\Actions\ManageInvitations;
use Modules\Core\Identity\Models\Invitation;
use Throwable;

/**
 * "Forgot your password?" (QA 17 Dec, Lakshmi B049): someone invited who has not set a password yet (a new owner right
 * after paying, a new agent) gets their set-password link again instead of "We can't find a user with that email
 * address". And the answer is the same whether or not the email has an account, so the page no longer tells anyone
 * who is signed up.
 */
final class ResetLinkController extends PasswordResetLinkController
{
    public function store(SendPasswordResetLinkRequest $request): Responsable
    {
        $email = Str::lower(trim((string) $request->input('email')));
        $status = $this->broker()->sendResetLink(['email' => $email]);
        if ($status === Password::RESET_THROTTLED) {
            return parent::store($request); // "Please wait before retrying" (says nothing about the account)
        }
        if ($status === Password::INVALID_USER) {
            $invitation = Invitation::query()->where('email', $email)->whereNull('accepted_at')->whereNull('revoked_at')->latest('id')->first();
            if ($invitation instanceof Invitation) {
                try {
                    app(ManageInvitations::class)->resend($invitation, null);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        return app(SuccessfulPasswordResetLinkRequestResponse::class, ['status' => Password::RESET_LINK_SENT]);
    }
}
