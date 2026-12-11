<?php

declare(strict_types=1);

namespace Modules\Crm\Inbox;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A one-to-one email from an agent; replies come back to the conversation through its reply address. */
final class MessageMail extends Mailable
{
    use Queueable;

    /**
     * @param  string|null  $signatureHtml  Dec 2026: the sender's signature (photo, name, license, brokerage, "Book a time"), shown
     *                                      under the message in mail apps that show HTML; the text version carries it as text.
     */
    public function __construct(public readonly string $subjectLine, public readonly string $text, public readonly string $fromName, public readonly string $replyAddress,
        public readonly ?string $signatureHtml = null, public readonly ?string $signatureText = null) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), $this->fromName),
            replyTo: [new Address($this->replyAddress, $this->fromName)],
            subject: $this->subjectLine,
        );
    }

    public function content(): Content
    {
        $text = $this->signatureText !== null && trim($this->signatureText) !== '' && ! str_contains($this->text, trim($this->signatureText))
            ? $this->text."\n\n--\n".trim($this->signatureText) : $this->text;
        if ($this->signatureHtml === null || trim($this->signatureHtml) === '') {
            return new Content(text: 'crm::inbox.message-text', with: ['text' => $text]);
        }

        return new Content(html: 'crm::inbox.message-html', text: 'crm::inbox.message-text', with: ['text' => $text, 'body' => $this->text, 'signature' => $this->signatureHtml]);
    }
}
