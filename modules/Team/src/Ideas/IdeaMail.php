<?php

declare(strict_types=1);

namespace Modules\Team\Ideas;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Owner's request (Dec 2026): whoever suggested an idea hears at every step, and is thanked when it is released. */
final class IdeaMail extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $headline, public readonly string $title, public readonly string $status, public readonly ?string $note, public readonly int $credits) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $signer = (array) config('core.welcome_signer');
        $mail = (new MailMessage)->subject($this->headline)->greeting($this->headline.'.')->line('**'.$this->title.'**')
            ->line(match ($this->status) {
                'planned' => 'Thank you. We have planned it, and we will tell you when we start building it.',
                'building' => 'Our team has started building it. We will tell you as soon as it is ready.',
                'released' => 'It is ready to use now. Thank you for helping shape RightAlly.'.($this->credits > 0 ? " We have added **{$this->credits} AI credits** to your account as our thanks." : ''),
                'declined' => 'Thank you for suggesting it. We are not planning it for now, and we keep every idea in mind.',
                default => 'Thank you. We have it, and we read every one.',
            });
        if ($this->note !== null && trim($this->note) !== '') {
            $mail->line('A note from our team: '.$this->note);
        }

        return $mail->action('See your ideas', url('/ideas'))
            ->salutation("Warm regards,  \n**".($signer['name'] ?? 'Sunil')."**  \n".($signer['title'] ?? 'CEO, RightAlly'));
    }
}
