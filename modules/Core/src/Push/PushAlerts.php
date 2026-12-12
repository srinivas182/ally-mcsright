<?php

declare(strict_types=1);

namespace Modules\Core\Push;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Support\Connections;

/**
 * Dec 2026: alerts on the person's phone or computer, the moment a new lead or a reply arrives, through the browser's
 * own push service (no app store). Each device is switched on by the person, from that device; the message says who
 * and what, and opening it goes straight to the lead. Nothing is sent until HQ has set the push keys.
 */
final class PushAlerts
{
    /** @return array{public: string, private: string, subject: string}|null */
    public static function keys(): ?array
    {
        $public = (string) config('core.webpush.public', '');
        $private = (string) config('core.webpush.private', '');

        return $public !== '' && $private !== '' ? ['public' => $public, 'private' => $private, 'subject' => (string) config('core.webpush.subject')] : null;
    }

    /** @param  array{endpoint: string, p256dh: string, auth: string, device?: string|null}  $in */
    public function subscribe(User $user, array $in): void
    {
        if (! str_starts_with($in['endpoint'], 'https://')) {
            throw ValidationException::withMessages(['endpoint' => 'This browser did not give a secure push address.']);
        }
        DB::connection(Connections::cell())->table('core_push_subscriptions')->updateOrInsert(['endpoint_hash' => hash('sha256', $in['endpoint'])],
            ['tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'endpoint' => mb_substr($in['endpoint'], 0, 600), 'public_key' => mb_substr($in['p256dh'], 0, 200),
                'auth_token' => mb_substr($in['auth'], 0, 100), 'device' => isset($in['device']) ? mb_substr((string) $in['device'], 0, 120) : null,
                'created_at' => now(), 'updated_at' => now()]);
    }

    public function unsubscribe(User $user, string $endpoint): void
    {
        DB::connection(Connections::cell())->table('core_push_subscriptions')->where('user_id', $user->id)->where('endpoint_hash', hash('sha256', $endpoint))->delete();
    }

    public function devices(User $user): int
    {
        return DB::connection(Connections::cell())->table('core_push_subscriptions')->where('user_id', $user->id)->count();
    }

    /**
     * Sends to every device the person switched on. Devices that no longer take alerts are forgotten.
     *
     * @param  array{title: string, body: string, url: string}  $message
     */
    public function send(User $user, array $message): int
    {
        if (self::keys() === null) {
            return 0;
        }
        $sent = 0;
        $sender = app(PushSender::class);
        foreach (DB::connection(Connections::cell())->table('core_push_subscriptions')->where('user_id', $user->id)->limit(10)->get() as $s) {
            try {
                if ($sender->send((string) $s->endpoint, (string) $s->public_key, (string) $s->auth_token, $message)) {
                    DB::connection(Connections::cell())->table('core_push_subscriptions')->where('id', $s->id)->update(['last_sent_at' => now()]);
                    $sent++;
                } else {
                    DB::connection(Connections::cell())->table('core_push_subscriptions')->where('id', $s->id)->delete();
                }
            } catch (\Throwable $e) {
                report($e); // an alert that can't be sent never stops the email
            }
        }

        return $sent;
    }
}
