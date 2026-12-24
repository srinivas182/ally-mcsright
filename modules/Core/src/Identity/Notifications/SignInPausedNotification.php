<?php

declare(strict_types=1);

namespace Modules\Core\Identity\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** SEC1 (24 Dec 2026): many wrong passwords for this account; sign-in is paused for the rest of the hour. */
final class SignInPausedNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly string $resetUrl) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('We paused sign-in to your RightAlly account')
            ->line('Someone typed the wrong password for your account many times in the last hour, so we paused sign-in for the rest of the hour.')
            ->line('If it was you, wait an hour or set a new password now. If it wasn\'t you, your account is safe: nobody got in. Setting a new password is a good idea.')
            ->action('Set a new password', $this->resetUrl)
            ->line('Turning on a passkey or two-step sign-in (Settings › Security) means a password alone can never open your account.');
    }
}
