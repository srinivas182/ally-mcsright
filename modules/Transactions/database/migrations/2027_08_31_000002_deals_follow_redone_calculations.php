<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\Connections;

/* QA 30 Dec 2026 (B201): open deals still pointing at commission figures that were redone when the cap moved. */
return new class extends Migration
{
    public function up(): void
    {
        rescue(function (): void {
            $db = DB::connection(Connections::cell());
            $rows = $db->table('tx_deals')->join('comp_calculations', 'comp_calculations.id', '=', 'tx_deals.calculation_id')
                ->where('comp_calculations.status', 'superseded')->whereNull('tx_deals.locked_at')->get(['tx_deals.id', 'tx_deals.ulid', 'tx_deals.tenant_id', 'comp_calculations.side']);
            foreach ($rows as $d) {
                $current = $db->table('comp_calculations')->where('tenant_id', $d->tenant_id)->where('deal_ref', $d->ulid)->where('side', $d->side)->whereIn('status', ['pending', 'final'])->max('id');
                if ($current !== null) {
                    $db->table('tx_deals')->where('id', $d->id)->update(['calculation_id' => (int) $current]);
                }
            }
        }, null, true);
    }

    public function down(): void {}
};
