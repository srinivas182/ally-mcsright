<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\Connections;

/**
 * QA3: two pages loading at once could add the starter pipelines and ready-made follow-up plans twice. This removes
 * the extra copies, keeping the first one, and only when nobody uses the copy (no contact in it, nobody enrolled).
 */
return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection(Connections::cell());

        // Pipelines: the same name and kind twice in one brokerage.
        $groups = $db->table('crm_pipelines')->select('tenant_id', 'name', 'kind', DB::raw('MIN(id) as keep'))->groupBy('tenant_id', 'name', 'kind')->havingRaw('COUNT(*) > 1')->get();
        foreach ($groups as $g) {
            $copies = $db->table('crm_pipelines')->where('tenant_id', $g->tenant_id)->where('name', $g->name)->where('kind', $g->kind)->where('id', '!=', $g->keep)->pluck('id');
            foreach ($copies as $id) {
                $stages = $db->table('crm_stages')->where('pipeline_id', $id)->pluck('id');
                $used = $db->table('crm_contacts')->where('tenant_id', $g->tenant_id)->where(fn ($q) => $q->where('pipeline_id', $id)->orWhereIn('stage_id', $stages))->exists();
                if (! $used) {
                    $db->table('crm_stages')->where('pipeline_id', $id)->delete();
                    $db->table('crm_pipelines')->where('id', $id)->delete();
                }
            }
        }

        // Ready-made follow-up plans: the same template twice in one brokerage.
        $plans = $db->table('crm_plans')->whereNotNull('template_key')->select('tenant_id', 'template_key', DB::raw('MIN(id) as keep'))->groupBy('tenant_id', 'template_key')->havingRaw('COUNT(*) > 1')->get();
        foreach ($plans as $g) {
            $copies = $db->table('crm_plans')->where('tenant_id', $g->tenant_id)->where('template_key', $g->template_key)->where('id', '!=', $g->keep)->pluck('id');
            foreach ($copies as $id) {
                if (! $db->table('crm_plan_enrollments')->where('plan_id', $id)->exists()) {
                    $db->table('crm_plan_steps')->where('plan_id', $id)->delete();
                    $db->table('crm_plans')->where('id', $id)->delete();
                }
            }
        }
    }

    public function down(): void
    {
        // The removed copies were unused duplicates; nothing to put back.
    }
};
