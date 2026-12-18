<?php

declare(strict_types=1);

namespace Modules\Billing\Signup;

use App\Models\User;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Core\Tenancy\Attributes\CrossTenantAccess;
use Modules\Core\Tenancy\CrossTenant;
use Modules\Core\Tenancy\Models\Tenant;

/** QA 17 Dec (Lakshmi B051): an email that already runs an active brokerage can't start a second one by mistake. */
#[CrossTenantAccess('Sign-up: is this email already the owner of an active brokerage')]
final class ActiveOwners
{
    public function has(string $email): bool
    {
        $active = Tenant::query()->where('status', 'active')->pluck('id')->all();

        return $active !== [] && CrossTenant::query(User::class, $this)->where('email', mb_strtolower(trim($email)))
            ->where('kind', UserKind::Owner)->where('status', UserStatus::Active)->whereIn('tenant_id', $active)->exists();
    }
}
