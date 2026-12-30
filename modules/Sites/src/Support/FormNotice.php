<?php

declare(strict_types=1);

namespace Modules\Sites\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

/**
 * QA 22 Dec (Lakshmi B143, B155): the message a website form shows after a problem, and what the visitor typed.
 *
 * Website pages are cached and have no session, so the message travels in the address. It used to be plain text, so
 * anyone could send a link that showed their own words ("call this number") in red on a brokerage's website. Now it
 * is sealed with the app key: only a message the website itself wrote is shown, and only for 15 minutes. What the
 * visitor typed comes back in the boxes, so nothing has to be typed again.
 */
final class FormNotice
{
    private const KEEP = ['name', 'email', 'phone', 'message', 'address', 'zip', 'friend_name', 'friend_email', 'friend_phone', 'brokerage', 'date', 'time',
        // QA 30 Dec (B255): the choices too ("I'm looking to", and a funnel's beds, size, budget and timing).
        'intent', 'beds', 'sqft', 'budget', 'timeline', 'preapproved', 'move_date', 'financing', 'sms_consent'];

    private const MINUTES = 15;

    /**
     * @param  array<string, mixed>  $old  what the visitor typed (only plain boxes are kept, never a password or code)
     */
    public static function back(string $back, string $message, string $anchor = '', array $old = [], string $param = 'error'): RedirectResponse
    {
        $old = array_map(fn ($v): string => mb_substr((string) $v, 0, 2000), array_filter(array_intersect_key($old, array_flip(self::KEEP)), 'is_scalar'));
        $sealed = Crypt::encryptString((string) json_encode(['m' => mb_substr($message, 0, 300), 'o' => $old, 't' => now()->getTimestamp()]));

        return redirect($back.(str_contains($back, '?') ? '&' : '?').$param.'='.rawurlencode($sealed).($anchor !== '' ? '#'.$anchor : ''), 303);
    }

    /**
     * The website's own message and what was typed, or nothing when the address carries anything else.
     *
     * @return array{message: string|null, old: array<string, string>}
     */
    public static function read(Request $request, string $param = 'error'): array
    {
        $raw = $request->query($param);
        if (! is_string($raw) || $raw === '') {
            return ['message' => null, 'old' => []];
        }
        try {
            $d = (array) json_decode(Crypt::decryptString($raw), true);
        } catch (DecryptException) {
            return ['message' => null, 'old' => []];
        }
        if ((int) ($d['t'] ?? 0) < now()->getTimestamp() - self::MINUTES * 60) {
            return ['message' => null, 'old' => []];
        }

        return ['message' => is_string($d['m'] ?? null) ? $d['m'] : null, 'old' => array_map('strval', (array) ($d['o'] ?? []))];
    }
}
