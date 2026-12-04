<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Support\Connections;
use Modules\Crm\Actions\Pipelines;
use Modules\Transactions\Pipeline\DealCards;

/**
 * OP1: deals not under contract yet become cards in the CRM pipelines (a listing in Sellers, anything else in Buyers),
 * in the stage that matches their old step (new, showing, offer), linked to the deal. A brokerage that never opened its
 * pipelines gets the starter Buyers and Sellers pipelines first.
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return Connections::cell();
    }

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        $deals = $db->table('tx_deals')->where('status', 'pre_contract')->whereNotNull('contact_id')
            ->whereNotIn('id', $db->table('crm_opportunities')->whereNotNull('deal_id')->select('deal_id'))->orderBy('id')->get();
        foreach ($deals->groupBy('tenant_id') as $tenantId => $list) {
            $pipelines = [];
            foreach (['buyer' => 'Buyers', 'seller' => 'Sellers'] as $kind => $name) {
                $pipelines[$kind] = $db->table('crm_pipelines')->where('tenant_id', $tenantId)->whereNull('owner_user_id')->where('kind', $kind)->orderBy('sort')->value('id')
                    ?? $this->starter((int) $tenantId, $kind, $name);
            }
            foreach ($list as $d) {
                if ($db->table('crm_contacts')->where('id', $d->contact_id)->doesntExist()) {
                    continue;
                }
                $kind = $d->type === 'listing' ? 'seller' : 'buyer';
                $stageName = DealCards::STAGE_NAMES[$kind][(string) ($d->pipeline_stage ?? 'new')] ?? 'New';
                $stage = $db->table('crm_stages')->where('pipeline_id', $pipelines[$kind])->where('name', $stageName)->value('id')
                    ?? $db->table('crm_stages')->where('pipeline_id', $pipelines[$kind])->whereNull('outcome')->orderBy('sort')->value('id');
                if ($stage === null) {
                    continue;
                }
                $db->table('crm_opportunities')->insert(['ulid' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'contact_id' => $d->contact_id, 'pipeline_id' => $pipelines[$kind],
                    'stage_id' => $stage, 'owner_user_id' => $d->agent_user_id, 'title' => mb_substr(($kind === 'seller' ? 'Selling: ' : 'Buying: ').$d->street, 0, 120),
                    'property' => mb_substr((string) $d->street, 0, 200), 'value_cents' => $d->price_cents > 0 ? $d->price_cents : null, 'source' => 'deal', 'deal_id' => $d->id,
                    'status' => 'open', 'stage_changed_at' => $d->pipeline_stage_at ?? $d->created_at, 'created_at' => $d->created_at ?? now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->table('crm_opportunities')->where('source', 'deal')->delete();
    }

    private function starter(int $tenantId, string $kind, string $name): int
    {
        $db = DB::connection($this->getConnection());
        $id = (int) $db->table('crm_pipelines')->insertGetId(['ulid' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'name' => $name, 'kind' => $kind,
            'sort' => $kind === 'buyer' ? 0 : 1, 'created_at' => now(), 'updated_at' => now()]);
        foreach (Pipelines::STARTER[$kind] as $i => $stage) {
            [$stageName, $outcome] = is_array($stage) ? $stage : [$stage, null];
            $db->table('crm_stages')->insert(['ulid' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'pipeline_id' => $id, 'name' => $stageName, 'outcome' => $outcome,
                'sort' => $i, 'probability' => Pipelines::PROBABILITY[$stageName], 'under_contract' => $stageName === 'Under contract', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }
};
