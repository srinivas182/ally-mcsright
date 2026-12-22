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

    /**
     * @param  list<string>  $forms
     * @param  array{state: string, where: string, steps: list<string>}|null  $guide  where this state's forms come from
     */
    public function __construct(public readonly string $agent, public readonly string $street, public readonly array $forms, public readonly ?array $guide = null) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject("Forms to add for {$this->agent}'s contract ({$this->street})")
            ->line("{$this->agent} is writing a contract for {$this->street}, and these forms aren't in your brokerage's forms yet:")
            ->line(implode('; ', $this->forms));
        if ($this->guide !== null) {
            // Dec 2026 (owner): a guide for the state, so the broker knows where to get each form.
            $mail->line("Where to get them ({$this->guide['state']}): {$this->guide['where']}");
            foreach ($this->guide['steps'] as $i => $step) {
                $mail->line(($i + 1).'. '.$step);
            }
        } else {
            $mail->line('Upload them once under Forms › Contract forms. Every agent can then use them.');
        }

        return $mail->line('Your agent\'s answers are saved; they carry on as soon as the forms are in.')
            ->action('Open contract forms', url('/forms/contract-forms'));
    }
}
