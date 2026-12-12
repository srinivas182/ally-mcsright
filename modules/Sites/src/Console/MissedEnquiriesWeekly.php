<?php

declare(strict_types=1);

namespace Modules\Sites\Console;

use Illuminate\Console\Command;
use Modules\Core\Tenancy\Attributes\CrossTenantAccess;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use Modules\Sites\Agents\MissedEnquiries;

/** Dec 2026: weekly, tells agents without a plan how many enquiries from their page went to the broker. */
#[CrossTenantAccess('Tells each brokerage\'s own agents about their own seat, inside that brokerage\'s tenant context')]
final class MissedEnquiriesWeekly extends Command
{
    protected $signature = 'sites:missed-enquiries';

    protected $description = 'Tell agents without a plan how many enquiries went to the broker this week';

    public function handle(TenantContext $tenants): int
    {
        $told = 0;
        foreach (Tenant::query()->where('status', 'active')->where('type', '!=', 'hq')->get() as $tenant) {
            try {
                $told += (int) $tenants->runAs($tenant, fn (): int => app(MissedEnquiries::class)->weekly());
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $this->info("Told {$told} agent(s).");

        return self::SUCCESS;
    }
}
