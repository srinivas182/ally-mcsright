<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/**
 * Owner's request (Dec 2026): an agent can refer a client to any agent, including one who isn't on RightAlly. The
 * broker approves it first, because the referral fee is paid brokerage to brokerage.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(Connections::cell())->create('network_outside_referrals', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->tenant();
            $table->unsignedBigInteger('user_id'); // the sending agent
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->string('client_name', 120);
            $table->string('side', 10); // buyer, seller
            $table->string('area', 120);
            $table->string('needs', 600)->nullable();
            $table->string('to_name', 120);
            $table->string('to_brokerage', 160);
            $table->string('to_state', 2)->nullable();
            $table->string('to_licence', 40)->nullable();
            $table->string('to_email', 190)->nullable();
            $table->string('to_phone', 30)->nullable();
            $table->decimal('fee_percent', 5, 2);
            $table->string('status', 20)->default('waiting');
            $table->string('broker_note', 500)->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('fee_received_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status'], 'net_outside_status_idx');
            $table->index(['tenant_id', 'user_id'], 'net_outside_user_idx');
        });
    }

    public function down(): void
    {
        Schema::connection(Connections::cell())->dropIfExists('network_outside_referrals');
    }
};
