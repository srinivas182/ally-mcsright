<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\Connections;

/* QA 30 Dec 2026 (B177): leads still marked "In the pond" although their person was claimed by an agent. */
return new class extends Migration
{
    public function up(): void
    {
        rescue(function (): void {
            $db = DB::connection(Connections::cell());
            $rows = $db->table('crm_leads')->join('crm_contacts', 'crm_contacts.id', '=', 'crm_leads.contact_id')
                ->where('crm_leads.status', 'pond')->whereNotNull('crm_contacts.owner_user_id')->whereNull('crm_contacts.in_pond_since')
                ->get(['crm_leads.id', 'crm_contacts.owner_user_id']);
            foreach ($rows as $r) {
                $db->table('crm_leads')->where('id', $r->id)->update(['status' => 'assigned', 'assigned_user_id' => $r->owner_user_id, 'assigned_at' => now()]);
            }
        }, null, true);
    }

    public function down(): void {}
};
