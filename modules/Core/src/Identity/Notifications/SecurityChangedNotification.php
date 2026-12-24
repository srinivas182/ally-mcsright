<?php

declare(strict_types=1);

namespace Modules\Core\Identity\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * SEC2: an email whenever the way someone signs in changes — password changed or reset, two-step sign-in turned off —
 * with the same "Not you? Secure my account" link as the new-device email, so a stolen account is noticed at once.
 */
final class SecurityChangedNotification extends Notification
{
    use Queueable;

    /** @param 'password_changed'|'password_reset'|'two_step_off' $change */
    public function __construct(public readonly string $change, public readonly string $secureUrl) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        [$subject, $line] = match ($this->change) {
            'password_reset' => ['Your RightAlly password was reset', 'Your password was reset with a reset link, and you were signed out on every other device.'],
            'two_step_off' => ['Two-step sign-in was turned off on your RightAlly account', 'Two-step sign-in (the code from your authenticator app) was turned off for your account.'],
            default => ['Your RightAlly password was changed', 'Your password was changed, and you were signed out on every other device.'],
        };

        return (new MailMessage)
            ->subject($subject)
            ->line($line)
            ->line('If this was you, there is nothing to do.')
            ->action('Not you? Secure my account', $this->secureUrl)
            ->line('Securing your account signs you out everywhere and asks you to set a new password.');
    }
}
