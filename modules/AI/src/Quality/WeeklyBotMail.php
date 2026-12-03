<?php

declare(strict_types=1);

namespace Modules\AI\Quality;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** AI-7: Monday's email to HQ: last week, bot by bot, and what the website chat brought in. */
final class WeeklyBotMail extends Notification
{
    use Queueable;

    /** @param  array{from: string, to: string, bots: list<array{feature: string, name: string, calls: int, failed: int, cost_cents: int, avg_seconds: float, up: int, down: int, reason: string|null, watch: bool}>, website: array{conversations: int, questions: int, off_topic: int, leads: int, calls: int, showings: int}}  $report */
    public function __construct(public readonly array $report) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $r = $this->report;
        $w = $r['website'];
        $watch = array_values(array_filter($r['bots'], fn (array $b): bool => $b['watch']));
        $mail = (new MailMessage)->subject('AI this week: '.(count($watch) === 0 ? 'all bots healthy' : count($watch).' bot(s) need a look'))
            ->line("{$r['from']} to {$r['to']}.")
            ->line("Website chat: {$w['conversations']} conversations, {$w['questions']} questions, {$w['leads']} leads, {$w['calls']} calls and {$w['showings']} showings booked.");
        foreach ($watch as $b) {
            $mail->line(sprintf('Needs a look: %s. %d of %d calls failed, %d thumbs down.%s', $b['name'], $b['failed'], $b['calls'], $b['down'], $b['reason'] !== null && $b['reason'] !== '' ? ' '.$b['reason'] : ''));
        }
        foreach (array_slice(array_filter($r['bots'], fn (array $b): bool => $b['calls'] > 0), 0, 12) as $b) {
            $mail->line(sprintf('%s: %d calls, %d failed, $%s, %.1fs average, %d up / %d down.', $b['name'], $b['calls'], $b['failed'], number_format($b['cost_cents'] / 100, 2), $b['avg_seconds'], $b['up'], $b['down']));
        }

        return $mail->action('Open AI quality', url('/hq/ai/quality'));
    }
}
