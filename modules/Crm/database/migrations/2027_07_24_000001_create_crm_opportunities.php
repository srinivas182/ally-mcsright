<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Core\Support\Connections;

/**
 * OP1: opportunities. A person can be buying and selling at once, so each pipeline card is its own record (value,
 * expected close, home, agent, source, won or lost) instead of a single stage on the contact. Pipelines can belong to
 * one agent (private); stages carry a probability and an "Under contract" marker. Contacts already in a stage get
 * their card here; the contact's own stage stays as a copy of their latest card, so older screens keep working.
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return Connections::cell();
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());
        $schema->table('crm_pipelines', function (Blueprint $table): void {
            $table->unsignedBigInteger('owner_user_id')->nullable()->after('kind'); // an agent's private pipeline
            $table->index(['tenant_id', 'owner_user_id'], 'crm_pipelines_owner_idx');
        });
        $schema->table('crm_stages', function (Blueprint $table): void {
            $table->unsignedTinyInteger('probability')->nullable()->after('outcome'); // % likely to close, for the estimate
            $table->boolean('under_contract')->default(false)->after('probability'); // entering it starts the transaction
        });
        $schema->table('crm_lead_settings', function (Blueprint $table): void {
            $table->boolean('agent_pipelines')->default(true); // agents may make their own private pipelines
        });
        $schema->create('crm_opportunities', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->tenant();
            $table->foreignId('contact_id')->constrained('crm_contacts')->cascadeOnDelete();
            $table->foreignId('pipeline_id')->constrained('crm_pipelines')->cascadeOnDelete();
            $table->unsignedBigInteger('stage_id');
            $table->unsignedBigInteger('owner_user_id')->nullable(); // the agent working it
            $table->string('title', 120)->nullable();
            $table->unsignedBigInteger('value_cents')->nullable();
            $table->date('expected_close')->nullable();
            $table->string('property', 200)->nullable();
            $table->string('source', 40)->nullable();
            $table->unsignedBigInteger('lead_id')->nullable();
            $table->unsignedBigInteger('deal_id')->nullable(); // the transaction it became, or the deal it came from
            $table->string('status', 8)->default('open'); // open | won | lost
            $table->dateTime('stage_changed_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'pipeline_id', 'stage_id'], 'crm_opps_stage_idx');
            $table->index(['tenant_id', 'contact_id'], 'crm_opps_contact_idx');
            $table->index(['tenant_id', 'owner_user_id', 'status'], 'crm_opps_owner_idx');
            $table->index(['tenant_id', 'deal_id'], 'crm_opps_deal_idx');
        });

        // The starter stages get a likelihood to close and their "Under contract" marker; brokers can change them.
        $db = DB::connection($this->getConnection());
        foreach (['New' => 5, 'Nurture' => 10, 'Actively searching' => 20, 'Showing' => 35, 'Offer made' => 60, 'Appointment set' => 20, 'Listing signed' => 50,
            'Active listing' => 60, 'Under contract' => 85, 'Closed' => 100, 'Lost' => 0] as $name => $pct) {
            $db->table('crm_stages')->where('name', $name)->update(['probability' => $pct, 'under_contract' => $name === 'Under contract']);
        }

        // Everyone already in a stage gets their card, with the same agent and the date they entered it.
        $db->table('crm_contacts')->whereNotNull('stage_id')->whereNotNull('pipeline_id')->orderBy('id')
            ->select(['id', 'tenant_id', 'pipeline_id', 'stage_id', 'owner_user_id', 'stage_changed_at', 'created_at'])
            ->chunk(500, function ($contacts) use ($db): void {
                $outcomes = $db->table('crm_stages')->whereIn('id', $contacts->pluck('stage_id'))->pluck('outcome', 'id');
                $rows = [];
                foreach ($contacts as $c) {
                    $outcome = $outcomes[$c->stage_id] ?? null;
                    $rows[] = ['ulid' => (string) Str::ulid(), 'tenant_id' => $c->tenant_id, 'contact_id' => $c->id, 'pipeline_id' => $c->pipeline_id, 'stage_id' => $c->stage_id,
                        'owner_user_id' => $c->owner_user_id, 'source' => 'contact', 'status' => in_array($outcome, ['won', 'lost'], true) ? $outcome : 'open',
                        'stage_changed_at' => $c->stage_changed_at ?? $c->created_at, 'closed_at' => in_array($outcome, ['won', 'lost'], true) ? ($c->stage_changed_at ?? now()) : null,
                        'created_at' => $c->stage_changed_at ?? $c->created_at ?? now(), 'updated_at' => now()];
                }
                $db->table('crm_opportunities')->insert($rows);
            });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        $schema->dropIfExists('crm_opportunities');
        $schema->table('crm_lead_settings', fn (Blueprint $table) => $table->dropColumn('agent_pipelines'));
        $schema->table('crm_stages', fn (Blueprint $table) => $table->dropColumn(['probability', 'under_contract']));
        $schema->table('crm_pipelines', function (Blueprint $table): void {
            $table->dropIndex('crm_pipelines_owner_idx');
            $table->dropColumn('owner_user_id');
        });
    }
};
