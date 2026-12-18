<?php

declare(strict_types=1);

namespace Modules\Forms\Contracts;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** QA 16 Dec (Lakshmi B043): an agent's contract needs forms the brokerage hasn't added yet; the broker is told which. */
final class FormsMissingMail extends Notification
{
    use Queueable;

    /** @param list<string> $forms */
    public function __construct(public readonly string $agent, public readonly string $street, public readonly array $forms) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject("Forms to add for {$this->agent}'s contract ({$this->street})")
            ->line("{$this->agent} is writing a contract for {$this->street}, and these forms aren't in your brokerage's forms yet:")
            ->line(implode('; ', $this->forms))
            ->line('Connect your association\'s library (for example TREC) or upload them once under Forms. Every agent can then use them.')
            ->action('Open Forms', url('/forms/libraries'));
    }
}
