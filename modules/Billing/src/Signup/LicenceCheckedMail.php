<?php

declare(strict_types=1);

namespace Modules\Billing\Signup;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** B1: to the person signing up: their license was confirmed with the state (with a link to finish), or it is not active. */
final class LicenceCheckedMail extends Notification
{
    use Queueable;

    public function __construct(public readonly string $brokerage, public readonly string $name, public readonly ?string $finishUrl) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $first = trim((string) strtok($this->name, ' '));
        $mail = (new MailMessage)->greeting('Hi '.($first !== '' ? $first : 'there').',');
        if ($this->finishUrl !== null) {
            return $mail->subject('Your license is confirmed: finish signing up '.$this->brokerage)
                ->line('We have confirmed your real estate license with the state. You can now finish signing up '.$this->brokerage.' for RightAlly.')
                ->action('Finish signing up', $this->finishUrl)
                ->line('The link takes you back to your sign-up with everything filled in.');
        }

        return $mail->subject('We could not confirm your license')
            ->line('We checked the state\'s records and could not confirm an active real estate license for '.$this->brokerage.'. An active license is required to sign up, so nothing has been charged.')
            ->line('If your license has just been issued or renewed, or you think this is a mistake, reply to this email and we will look again.');
    }
}
