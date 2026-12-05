<?php

declare(strict_types=1);

namespace Modules\Billing;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Reject and refund: tells the person (and the owner, for an agent) what happened and why. */
final class RefundMail extends Notification
{
    use Queueable;

    public function __construct(public readonly string $subject, public readonly string $line) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject($this->subject)->line($this->line);
    }
}
