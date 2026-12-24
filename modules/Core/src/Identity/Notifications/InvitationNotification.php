<?php

declare(strict_types=1);

namespace Modules\Core\Identity\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The invitation email. Carries the only copy of the raw token.
 *
 * EM3: written to the person by name. A brokerage owner who has just signed up gets a welcome with their first steps;
 * everyone else hears who invited them, to which brokerage, and what they will use it for.
 */
final class InvitationNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $url,
        public readonly string $tenantName,
        public readonly ?string $inviterName,
        public readonly string $expiresOn,
        public readonly string $firstName = '',
        public readonly string $kind = '',
        public readonly string $officeHost = '',
        public readonly string $websiteHost = '',
        public readonly bool $websiteLive = false,
        /** 'auditor': an outside accountant with read-only access to the books, not a member of the team. */
        public readonly string $purpose = '',
    ) {
        $this->fromRightAlly = $this->kind === 'owner' && $this->inviterName === null;
    }

    /** EM5: a new brokerage's welcome comes from RightAlly itself (its look, signed by the founder). */
    public bool $fromRightAlly = false;

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $hello = trim($this->firstName) !== '' ? 'Hello '.trim($this->firstName).',' : 'Hello,';
        $where = $this->officeHost !== '' ? $this->officeHost : 'RightAlly';
        // A new brokerage's owner, straight after signing up: nobody invited them, they bought it.
        if ($this->fromRightAlly) {
            $signer = (array) config('core.welcome_signer');
            $first = trim($this->firstName) !== '' ? trim($this->firstName) : 'there';

            return (new MailMessage)
                ->subject("Welcome to the RightAlly family, {$first}")
                ->greeting($hello)
                ->line("Thank you for choosing RightAlly for **{$this->tenantName}**. It means a great deal that you trusted us with a business you have worked so hard to build, and we will look after it as if it were our own.")
                ->line('RightAlly and your website are ready. The one thing to do now is set your password:')
                ->action('Set my password', $this->url)
                ->line("You sign in to RightAlly at **{$where}**. Bookmark it: it is where you and your agents will sign in every day.")
                ->lines($this->websiteLines())
                ->line('When you are in, these three steps make the biggest difference in your first week:')
                ->line('**1. Add your license and your MLS board** under Settings, so your real listings replace the samples on your website.')
                ->line('**2. Bring your contacts and deals** with Switch to RightAlly. We do the heavy lifting.')
                ->line('**3. Invite your agents** under Team › People whenever you are ready.')
                ->line("{$first}, our whole team is here for you, from today and for as long as you are with us. If anything is unclear, simply reply to this email and a real person will answer.")
                ->line("For your security, the button above works once and expires on {$this->expiresOn}. If it has expired, reply to this email and we will send a new one.")
                ->salutation("Warm regards,  \n**".($signer['name'] ?? 'Sunil')."**  \n".($signer['title'] ?? 'CEO, RightAlly'));
        }
        if ($this->purpose === 'auditor') {
            return (new MailMessage)
                ->subject(($this->inviterName ?? $this->tenantName)." gave you read-only access to {$this->tenantName}'s books")
                ->greeting($hello)
                ->line(($this->inviterName !== null ? "**{$this->inviterName}**" : $this->tenantName)." has given you read-only access to **{$this->tenantName}**'s books in RightAlly, as their outside accountant or auditor.")
                ->line('You can read the books and download statements and audit packs. You cannot change anything, and your access ends by itself on the date your client chose.')
                ->action('Accept and set your password', $this->url)
                ->line("This link works once and expires on {$this->expiresOn}. Didn't expect this email? You can safely ignore it.")
                ->salutation("Thank you,  \n{$this->tenantName}");
        }
        $role = match ($this->kind) {
            'owner' => 'an owner', 'staff' => 'a member of staff', 'assistant' => 'an assistant', default => 'an agent',
        };

        return (new MailMessage)
            ->subject(($this->inviterName ?? $this->tenantName)." invited you to join {$this->tenantName}")
            ->greeting($hello)
            ->line(($this->inviterName !== null ? "**{$this->inviterName}** has invited you" : 'You have been invited')." to join **{$this->tenantName}** as {$role}.")
            ->line("{$this->tenantName} uses RightAlly for its leads, deals, listings and paperwork, all in one place. Accept the invitation to set your password and get started.")
            ->action('Accept the invitation', $this->url)
            ->lines($this->websiteLines())
            ->line("This link works once and expires on {$this->expiresOn}. Didn't expect this email? You can safely ignore it.")
            ->salutation("See you inside,  \nThe {$this->tenantName} team");
    }

    /**
     * WS1: the website's address, kept apart from the back office's (owners mixed the two up).
     *
     * @return list<string>
     */
    private function websiteLines(): array
    {
        if ($this->websiteHost === '') {
            return [];
        }
        $url = 'https://'.$this->websiteHost;

        return $this->websiteLive
            ? ["Your website, the one your clients see, is at **[{$this->websiteHost}]({$url})**. It is live now, with sample homes until your MLS board is approved. This is the address to share with clients; the back office above is only for you and your team."]
            : ["Your website, the one your clients see, will be at **{$this->websiteHost}**. It goes live as soon as your license is checked. The back office above is only for you and your team."];
    }
}
