<?php

declare(strict_types=1);

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 16 Dec 2026 (owner's request): passkeys made at a brokerage's address before passkeys moved to one shared address
 * (PR #531, live 05:12 UTC) can never work again, but still counted as "two-step set up", so their owners could not
 * sign in. This removes them; the person signs in with their email and password and is asked to add a passkey again.
 * HQ passkeys are kept (HQ's address did not change). Shows what it would remove unless --force is given.
 */
final class RemoveOldPasskeys extends Command
{
    /** When the shared passkey address went live. */
    public const CUTOFF = '2026-12-16 05:12:38';

    protected $signature = 'security:remove-old-passkeys {--force : Remove them (without it, only shows how many)}';

    protected $description = 'Remove brokerage passkeys made before passkeys moved to one shared address (16 Dec 2026)';

    public function handle(): int
    {
        $old = DB::table('passkeys')
            ->join('users', 'users.id', '=', 'passkeys.user_id')
            ->join('tenants', 'tenants.id', '=', 'users.tenant_id')
            ->where('tenants.type', '!=', 'hq')
            ->where('users.kind', '!=', 'hq_staff')
            ->where('passkeys.created_at', '<', self::CUTOFF);

        $count = (clone $old)->count();
        $people = (clone $old)->distinct()->count('passkeys.user_id');
        $this->info("Old brokerage passkeys: {$count}, belonging to {$people} people. HQ passkeys are kept.");

        if (! $this->option('force')) {
            $this->line('Nothing removed. Run again with --force to remove them.');

            return self::SUCCESS;
        }

        $removed = DB::table('passkeys')->whereIn('id', (clone $old)->pluck('passkeys.id'))->delete();
        $this->info("Removed {$removed}. Those people sign in with their email and password, then add a passkey again.");

        return self::SUCCESS;
    }
}
