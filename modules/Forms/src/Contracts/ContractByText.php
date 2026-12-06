<?php

declare(strict_types=1);

namespace Modules\Forms\Contracts;

use App\Models\User;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Enums\UserStatus;

/**
 * CA4 (Dec 2026): an agent texts the brokerage's RightAlly number "contract …". The reply is only a link to sign in
 * and start: a phone number alone never proves who is texting and texts are not private, so no contract terms, client
 * details or deal addresses are sent or taken by text (owner's decision, with the recommendation).
 */
final class ContractByText
{
    /** The reply for a "contract" text from one of the brokerage's own people, or null (anyone else: not ours). */
    public static function reply(string $from, string $body): ?string
    {
        if (preg_match('/^\s*(write\s+(a\s+)?)?contracts?\b/i', $body) !== 1) {
            return null;
        }
        $user = User::query()->where('phone', $from)->whereIn('kind', [UserKind::Owner, UserKind::Staff, UserKind::Agent])->where('status', UserStatus::Active)->first();
        if ($user === null) {
            return null;
        }
        app(AuditLogger::class)->record('forms.contract.text_start', metadata: ['user' => $user->id], severity: 'info');

        return 'RightAlly: to write a contract, sign in and open the deal, then Forms > Write the contract: '.url('/deals')
            .' . For your clients\' privacy, contract details are never sent by text.';
    }
}
