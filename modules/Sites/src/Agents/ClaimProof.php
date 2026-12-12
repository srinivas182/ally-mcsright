<?php

declare(strict_types=1);

namespace Modules\Sites\Agents;

use Illuminate\Support\Facades\Crypt;

/**
 * Dec 2026: proof that someone claimed an agent page (license number on the state's record, plus a code emailed to
 * them), good for 24 hours. The join form trusts it to fill itself in; sign-up still checks the license as always.
 */
final class ClaimProof
{
    /** @param  array{slug: string, name: string, number: string, state: string}  $firm */
    public static function make(array $firm, string $email): string
    {
        return Crypt::encryptString((string) json_encode(['slug' => $firm['slug'], 'name' => $firm['name'], 'email' => $email, 'state' => $firm['state'],
            'licence' => $firm['number'], 'exp' => time() + 86400]));
    }

    /**
     * What a proof says (null when it's forged, expired or for another page).
     *
     * @return array{slug: string, name: string, email: string, state: string, licence: string}|null
     */
    public static function read(string $token, ?string $slug = null): ?array
    {
        try {
            $p = json_decode(Crypt::decryptString($token), true);
        } catch (\Throwable) {
            return null;
        }
        if (! is_array($p) || (int) ($p['exp'] ?? 0) < time() || ($slug !== null && ($p['slug'] ?? null) !== $slug)) {
            return null;
        }

        return ['slug' => (string) $p['slug'], 'name' => (string) ($p['name'] ?? ''), 'email' => (string) ($p['email'] ?? ''), 'state' => (string) ($p['state'] ?? ''),
            'licence' => (string) ($p['licence'] ?? '')];
    }
}
