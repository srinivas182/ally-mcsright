<?php

declare(strict_types=1);

namespace Modules\Transactions;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** QA 16 Dec (Lakshmi B030): the agent hears at once when the broker asks for a document to be fixed. */
final class FixRequestedMail extends Notification
{
    use Queueable;

    public function __construct(public readonly string $document, public readonly string $street, public readonly string $reason, public readonly string $by, public readonly string $dealUlid) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject("Please fix: {$this->document} ({$this->street})")
            ->line("{$this->by} asked you to fix the {$this->document} on {$this->street}.")
            ->line("What to fix: {$this->reason}")
            ->line('Upload the corrected document on the deal\'s Documents tab and it goes back for review.')
            ->action('Open the deal', url('/deals/'.$this->dealUlid.'#documents'));
    }
}
