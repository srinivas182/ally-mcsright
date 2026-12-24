<?php

declare(strict_types=1);

namespace Modules\Learn;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Core\Push\WebPushChannel;

/** Story 14: the agent is told when their broker assigns them a course, with the due date, so it does not wait unseen. */
final class CourseAssigned extends Notification
{
    use Queueable;

    public function __construct(public readonly string $course, public readonly string $by, public readonly ?string $dueOn, public readonly int $minutes, public readonly string $url) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', WebPushChannel::class];
    }

    /** @return array{title: string, body: string, url: string} */
    public function toWebPush(object $notifiable): array
    {
        return ['title' => 'New training: '.$this->course, 'body' => $this->line(), 'url' => $this->url];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('New training: '.$this->course)->line($this->line())->action('Start the course', $this->url);
    }

    public function line(): string
    {
        return "{$this->by} asked you to take \"{$this->course}\""
            .($this->minutes > 0 ? " (about {$this->minutes} minutes)" : '')
            .($this->dueOn !== null ? ', by '.$this->dueOn : '').'. You can stop and pick it up again any time.';
    }
}
