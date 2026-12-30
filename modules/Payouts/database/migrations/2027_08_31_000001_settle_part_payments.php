<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\Connections;

/*
| QA 30 Dec 2026 (B164): a deal paid in parts ($11,000 then $1,000 against $12,000) was settled, but the first part
| kept its "short" status, so its payout stayed held for a difference of $0. Where a later payment settled the deal
| (matched), the earlier parts are marked settled as well. Amounts and the books are not touched.
*/
return new class extends Migration
{
    public function up(): void
    {
        rescue(function (): void {
            $db = DB::connection(Connections::cell());
            $deals = $db->table('pay_receipts')->where('status', 'matched')->distinct()->pluck('deal_id');
            foreach ($deals as $dealId) {
                $db->table('pay_receipts')->where('deal_id', $dealId)->where('status', 'short')->update(['status' => 'matched', 'updated_at' => now()]);
            }
        }, null, true);
    }

    public function down(): void {}
};
