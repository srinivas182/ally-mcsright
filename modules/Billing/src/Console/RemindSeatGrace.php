<?php

declare(strict_types=1);

namespace Modules\Billing\Console;

use Illuminate\Console\Command;
use Modules\Billing\SeatGrace;
use Modules\Core\Tenancy\Attributes\CrossTenantAccess;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;

/** Grace period (Dec 2026): tells agents without a seat, in each brokerage, before their enquiries go to the broker. */
#[CrossTenantAccess('Tells each brokerage\'s own agents about their own seat, inside that brokerage\'s tenant context')]
final class RemindSeatGrace extends Command
{
    protected $signature = 'billing:seat-grace';

    protected $description = 'Tell agents without a seat before their website enquiries go to the broker';

    public function handle(TenantContext $tenants): int
    {
        $told = 0;
        foreach (Tenant::query()->where('status', 'active')->where('type', '!=', 'hq')->get() as $tenant) {
            try {
                $told += (int) $tenants->runAs($tenant, fn (): int => app(SeatGrace::class)->remind());
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $this->info("Told {$told} agent(s).");

        return self::SUCCESS;
    }
}
