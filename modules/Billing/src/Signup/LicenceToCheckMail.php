<?php

declare(strict_types=1);

namespace Modules\Billing\Signup;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** B1: to HQ staff: a sign-up waits for its license to be confirmed with the state (no records loaded for that state). */
final class LicenceToCheckMail extends Notification
{
    use Queueable;

    public function __construct(public readonly string $brokerage, public readonly string $owner, public readonly string $licences) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('License to confirm: '.$this->brokerage)
            ->line($this->owner.' finished signing up '.$this->brokerage.'. Their license could not be checked automatically: '.$this->licences.'.')
            ->line('Look it up on the state\'s license website, then press "License active" or "Not active" in Sign-ups. Nothing is charged until you confirm it.')
            ->action('Open Sign-ups', 'https://'.config('core.hq_host').'/hq/signups?status=check');
    }
}
