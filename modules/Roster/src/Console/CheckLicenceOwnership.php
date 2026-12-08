<?php

declare(strict_types=1);

namespace Modules\Roster\Console;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use Modules\Roster\Brokerage\BrokerageLicences;
use Throwable;

/**
 * Dec 2026: for HQ, once: existing brokerages' saved licenses that the state's records say are not the owner's (another
 * person's name, a sales agent's license, or a firm whose designated broker isn't theirs). Read-only: nothing is
 * blocked or changed; HQ reviews the list.
 */
final class CheckLicenceOwnership extends Command
{
    protected $signature = 'roster:licence-ownership';

    protected $description = "List brokerages' saved licenses that the state records show aren't the owner's (read-only)";

    public function handle(TenantContext $tenants): int
    {
        $rows = [];
        foreach (Tenant::query()->where('type', '!=', 'hq')->orderBy('id')->get() as $tenant) {
            try {
                $tenants->runAs($tenant, function () use ($tenant, &$rows): void {
                    $owner = User::query()->where('kind', UserKind::Owner)->orderBy('id')->first();
                    $saved = DB::connection(Connections::cell())->table('brokerage_licences')->where('tenant_id', $tenant->id)->get(['state', 'number']);
                    foreach ($saved as $l) {
                        $others = $saved->where('state', $l->state)->where('number', '!=', $l->number)->pluck('number')->map(fn ($n): string => (string) $n)->values()->all();
                        $r = BrokerageLicences::ownership((string) $l->state, (string) $l->state, (string) $l->number, (string) ($owner->name ?? ''), $others);
                        if ($r['block'] !== null) {
                            $rows[] = [(string) $tenant->name, (string) $l->state.' '.$l->number, (string) $r['issue'], $r['block']];
                        }
                    }
                });
            } catch (Throwable $e) {
                report($e);
            }
        }
        if ($rows === []) {
            $this->info('Every saved license matches its owner or firm in the state records.');

            return self::SUCCESS;
        }
        $this->table(['Brokerage', 'License', 'Issue', 'What the records say'], $rows);

        return self::SUCCESS;
    }
}
