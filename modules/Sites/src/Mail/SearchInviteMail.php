<?php

declare(strict_types=1);

namespace Modules\Sites\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Dec 2026: an agent's invitation to search homes on their website, signed in, with a personal link. */
final class SearchInviteMail extends Mailable
{
    public function __construct(public readonly string $first, public readonly string $agent, public readonly string $agentEmail, public readonly string $brokerage,
        public readonly string $note, public readonly string $link, public readonly int $days) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->agent.' set up your home search', replyTo: filter_var($this->agentEmail, FILTER_VALIDATE_EMAIL) !== false ? [new Address($this->agentEmail, $this->agent)] : []);
    }

    public function content(): Content
    {
        return new Content(view: 'sites::mail.search-invite', with: ['first' => $this->first, 'agent' => $this->agent, 'brokerage' => $this->brokerage,
            'note' => $this->note, 'link' => $this->link, 'days' => $this->days]);
    }
}
