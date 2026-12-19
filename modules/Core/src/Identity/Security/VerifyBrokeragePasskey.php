<?php

declare(strict_types=1);

namespace Modules\Core\Identity\Security;

use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Webauthn\PublicKeyCredential;

/**
 * Checks a passkey against the brokerage the person is signing in to.
 *
 * Watchtower 19 Dec 2026: since 16 Dec all brokerage addresses share one passkey address (PasskeysForThisHost), so the
 * browser can offer a passkey made at another brokerage, or one whose person was removed. The package then found the
 * passkey but no person in this brokerage, and crashed ("PasskeyVerified … must be of type Authenticatable, null
 * given"). Now the person sees the package's own message, "Passkey not recognized", and can sign in with a password.
 */
class VerifyBrokeragePasskey extends VerifyPasskey
{
    public function getPasskey(PublicKeyCredential $credential, bool $lock = false): Passkey
    {
        return self::belongsHere(parent::getPasskey($credential, $lock));
    }

    /** The passkey, if its person is in this brokerage (and not removed); otherwise "Passkey not recognized". */
    public static function belongsHere(Passkey $passkey): Passkey
    {
        if ($passkey->user()->first() === null) {
            throw InvalidPasskeyException::make('Passkey not recognized. It may have been removed from your account.');
        }

        return $passkey;
    }
}
