<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/**
 * Owner's request (Dec 2026): the broker decides whether agents may link their own CRM (Follow Up Boss, BoldTrail,
 * GoHighLevel …) and which of their clients come over: everything, only clients under contract and later, or only
 * closed deals. Existing brokerages keep what happens today (everything); new ones start at "under contract and later".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(Connections::cell())->create('crm_sync_rules', function (Blueprint $table): void {
            $table->id();
            $table->tenant();
            $table->boolean('agents_may_connect')->default(true);
            $table->string('what_syncs', 20)->default('under_contract'); // everything, under_contract, closed
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique('tenant_id', 'crm_sync_rules_tenant_unique');
        });
        // Existing portals: nothing changes for them.
        foreach (DB::connection(Connections::control())->table('tenants')->pluck('id') as $id) {
            DB::connection(Connections::cell())->table('crm_sync_rules')->insert(['tenant_id' => $id, 'agents_may_connect' => true, 'what_syncs' => 'everything',
                'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::connection(Connections::cell())->dropIfExists('crm_sync_rules');
    }
};
