<?php

declare(strict_types=1);

namespace Modules\Transactions\DealIq;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A message the agent approved, sent to someone on the deal; replies go to the agent (specs/ai/02, §1). */
final class PartyMessageMail extends Notification
{
    use Queueable;

    public function __construct(public readonly string $subject, public readonly string $body, public readonly string $agent, public readonly string $agentEmail,
        public readonly string $street) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->subject)->replyTo($this->agentEmail, $this->agent);
        $paras = array_values(array_filter(array_map('trim', preg_split('/\n{2,}/', $this->body) ?: []), fn (string $p): bool => $p !== ''));
        // A message that greets and signs off itself ("Hello everyone," ... "Thank you, Priya") is not wrapped in a
        // second "Hello," and a second signature.
        $mail->greeting($paras !== [] && preg_match('/^(hello|hi|dear|good (morning|afternoon|evening))\b[^\n]{0,60},?$/i', $paras[0]) === 1 ? (string) array_shift($paras) : 'Hello,');
        // A sign-off that ends with the agent's name ("Thank you,\nPriya Shah") keeps its words; the name is the salutation, once.
        $last = $paras !== [] ? (string) end($paras) : '';
        if ($last !== '' && preg_match('/^(?:(.*)\n)?\s*'.preg_quote($this->agent, '/').'\s*$/s', $last, $m) === 1) {
            array_pop($paras);
            $words = isset($m[1]) ? trim($m[1]) : '';
            if ($words !== '') {
                $paras[] = $words;
            }
        }
        foreach ($paras as $para) {
            $mail->line($para);
        }

        return $mail->salutation($this->agent);
    }
}
