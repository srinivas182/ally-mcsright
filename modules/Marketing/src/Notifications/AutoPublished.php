<?php

declare(strict_types=1);

namespace Modules\Marketing\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** CT2: "Published today without review", to the person who switched on automatic publishing, with how to take one down. */
final class AutoPublished extends Notification
{
    use Queueable;

    /** @param  list<array{title: string, url: string}>  $posts */
    public function __construct(public readonly array $posts, public readonly bool $hq = false) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $n = count($this->posts);
        $mail = (new MailMessage)->subject($n === 1 ? 'Published today: '.$this->posts[0]['title'] : $n.' posts published today')
            ->line('Automatic publishing is on, so '.($n === 1 ? 'this post went' : 'these posts went').' live today without review. Each passed the fair housing, facts and lookalike checks first.');
        foreach ($this->posts as $p) {
            $mail->line('• ['.$p['title'].']('.$p['url'].')');
        }
        $where = $this->hq ? 'https://'.config('core.hq_host').'/hq/website' : url('/settings/website/blog');

        return $mail->action('Take a post down', $where)
            ->line('To take one down, open it and switch it to Draft. To approve each post yourself again, switch off automatic publishing in '.($this->hq ? 'HQ → Content' : 'Settings → AI blog writer').'.');
    }
}
