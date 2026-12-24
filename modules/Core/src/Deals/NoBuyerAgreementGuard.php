<?php

declare(strict_types=1);

namespace Modules\Core\Deals;

final class NoBuyerAgreementGuard implements BuyerAgreementGuard
{
    public function missing(int $contactId): ?string
    {
        return null;
    }

    public function hasSigned(int $contactId): bool
    {
        return false;
    }
}
