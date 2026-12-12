<?php

declare(strict_types=1);

namespace Modules\Core\Push;

use App\Models\User;
use Illuminate\Notifications\Notification;

/** A notification channel: a notification with toWebPush() also goes to the person's phones and computers. */
final class WebPushChannel
{
    public function send(object $notifiable, Notification $notification): void
    {
        if (! $notifiable instanceof User || ! method_exists($notification, 'toWebPush')) {
            return;
        }
        /** @var array{title: string, body: string, url: string} $message */
        $message = $notification->toWebPush($notifiable);
        app(PushAlerts::class)->send($notifiable, $message);
    }
}
