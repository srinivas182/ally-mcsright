<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/**
 * CA3 (Dec 2026): the broker approves a contract made by the contract assistant before it goes to the client (owner's
 * decision: on by default, the brokerage can switch it off). Packets made before are not contracts here, so they send
 * exactly as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection(Connections::cell());
        $schema->table('form_packets', function (Blueprint $table): void {
            $table->boolean('contract')->default(false); // made by the contract assistant
            $table->string('broker_status', 16)->nullable(); // waiting, approved, returned
            $table->text('broker_note')->nullable();
            $table->unsignedBigInteger('broker_by')->nullable();
            $table->timestamp('broker_at')->nullable();
            $table->string('broker_hash', 64)->nullable(); // what was approved: any change after needs a new approval
        });
        $schema->table('form_settings', function (Blueprint $table): void {
            $table->boolean('contracts_need_broker')->nullable(); // null = on (the default)
        });
    }

    public function down(): void
    {
        $schema = Schema::connection(Connections::cell());
        $schema->table('form_packets', fn (Blueprint $t) => $t->dropColumn(['contract', 'broker_status', 'broker_note', 'broker_by', 'broker_at', 'broker_hash']));
        $schema->table('form_settings', fn (Blueprint $t) => $t->dropColumn('contracts_need_broker'));
    }
};
