<?php

declare(strict_types=1);

namespace Modules\Core\Push;

use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/** Sends one push message to one device; answers false when the device no longer takes them (then it is forgotten). */
class PushSender
{
    /** @param  array{title: string, body: string, url: string}  $message */
    public function send(string $endpoint, string $publicKey, string $authToken, array $message): bool
    {
        $keys = PushAlerts::keys();
        if ($keys === null) {
            return true;
        }
        $push = new WebPush(['VAPID' => ['subject' => $keys['subject'], 'publicKey' => $keys['public'], 'privateKey' => $keys['private']]], ['TTL' => 3600, 'urgency' => 'high']);
        $report = $push->sendOneNotification(Subscription::create(['endpoint' => $endpoint, 'publicKey' => $publicKey, 'authToken' => $authToken]),
            (string) json_encode($message));

        return ! $report->isSubscriptionExpired();
    }
}
