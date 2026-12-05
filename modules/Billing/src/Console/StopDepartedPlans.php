<?php

declare(strict_types=1);

namespace Modules\Billing\Console;

use Illuminate\Console\Command;
use Modules\Billing\AgentLeft;
use Modules\Core\Tenancy\Attributes\CrossTenantAccess;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;

/**
 * Dec 2026: agents who left a brokerage are never charged again. Stops any plan still running for a departed agent
 * (the catch-up for agents who left before plans stopped on leaving, then a daily safety net), and lists them.
 */
#[CrossTenantAccess('Stops each brokerage\'s own departed agents\' plans, inside that brokerage\'s tenant context')]
final class StopDepartedPlans extends Command
{
    protected $signature = 'billing:stop-departed';

    protected $description = 'Stop the plans of agents who left their brokerage, so they are not charged again';

    public function handle(TenantContext $tenants): int
    {
        $total = 0;
        foreach (Tenant::query()->where('type', '!=', 'hq')->get() as $tenant) {
            try {
                $names = (array) $tenants->runAs($tenant, fn (): array => app(AgentLeft::class)->stopDeparted());
            } catch (\Throwable $e) {
                report($e);

                continue;
            }
            foreach ($names as $name) {
                $this->line("{$tenant->name}: {$name}");
            }
            $total += count($names);
        }
        $this->info("Stopped {$total} plan(s) of agents who left.");

        return self::SUCCESS;
    }
}
