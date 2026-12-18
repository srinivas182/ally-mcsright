<?php

declare(strict_types=1);

namespace Modules\Transactions;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** QA 16 Dec (Lakshmi B026): the agent's deal has closed, and the brokerage is asked to close it in RightAlly. */
final class CloseRequestedMail extends Notification
{
    use Queueable;

    public function __construct(public readonly string $agent, public readonly string $street, public readonly string $closedOn, public readonly string $note, public readonly string $dealUlid) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject("Please close {$this->street}: {$this->agent} says it closed")
            ->line("{$this->agent} says {$this->street} closed on {$this->closedOn}.");
        if ($this->note !== '') {
            $mail->line("Their note: {$this->note}");
        }

        return $mail->line('Check the documents, then press Close the deal. That works out the final commission and revenue share.')
            ->action('Open the deal', url('/deals/'.$this->dealUlid));
    }
}
