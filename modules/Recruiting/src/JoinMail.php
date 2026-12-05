<?php

declare(strict_types=1);

namespace Modules\Recruiting;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Join-page emails while a license is confirmed by hand: to the owners ("a license to confirm") and to the agent
 * (confirmed, with the link to finish, or not confirmed). Owners also see it in their notifications.
 */
final class JoinMail extends Notification
{
    use Queueable;

    public function __construct(public readonly string $subject, public readonly string $line, public readonly ?string $url = null, public readonly string $action = 'Open') {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->subject)->line($this->line);

        return $this->url !== null ? $mail->action($this->action, $this->url) : $mail;
    }
}
