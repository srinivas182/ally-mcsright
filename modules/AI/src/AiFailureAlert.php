<?php

declare(strict_types=1);

namespace Modules\AI;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** One or more AI features failed for more than a fifth of their calls in the last hour. */
final class AiFailureAlert extends Notification
{
    use Queueable;

    /** @param  list<array{feature: string, calls: int, failed: int, reason: string}>  $failing */
    public function __construct(public readonly array $failing) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject(count($this->failing).' AI feature(s) failing')->line('In the last hour:');
        foreach ($this->failing as $f) {
            $mail->line(sprintf('%s: %d of %d calls failed. %s', $f['feature'], $f['failed'], $f['calls'], $f['reason']));
        }

        return $mail->action('Open the AI page', url('/hq/ai'))->line('Use "Test all AI features" under Routes to see every feature, green or red, with the reason.');
    }
}
