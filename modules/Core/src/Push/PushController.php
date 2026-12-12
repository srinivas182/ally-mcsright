<?php

declare(strict_types=1);

namespace Modules\Core\Push;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Dec 2026: a device switches its alerts on or off (from that device, by the person). */
final class PushController
{
    public function subscribe(Request $request, PushAlerts $alerts): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:600'], 'keys.p256dh' => ['required', 'string', 'max:200'], 'keys.auth' => ['required', 'string', 'max:100'],
            'device' => ['nullable', 'string', 'max:120']]);
        $alerts->subscribe($user, ['endpoint' => (string) $data['endpoint'], 'p256dh' => (string) $data['keys']['p256dh'], 'auth' => (string) $data['keys']['auth'],
            'device' => $data['device'] ?? null]);

        return response()->json(['ok' => true, 'devices' => $alerts->devices($user)]);
    }

    public function unsubscribe(Request $request, PushAlerts $alerts): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $alerts->unsubscribe($user, (string) $request->validate(['endpoint' => ['required', 'string', 'max:600']])['endpoint']);

        return response()->json(['ok' => true]);
    }
}
