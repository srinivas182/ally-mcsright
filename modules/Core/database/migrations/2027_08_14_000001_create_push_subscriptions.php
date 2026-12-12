<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/** Dec 2026: phones and computers that get RightAlly's alerts (new leads, replies) as push notifications. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(Connections::cell())->create('core_push_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->tenant();
            $table->unsignedBigInteger('user_id');
            $table->string('endpoint', 600);
            $table->char('endpoint_hash', 64);
            $table->string('public_key', 200);
            $table->string('auth_token', 100);
            $table->string('device', 120)->nullable();
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'endpoint_hash'], 'core_push_endpoint_unique');
            $table->index(['tenant_id', 'user_id'], 'core_push_user_idx');
        });
    }

    public function down(): void
    {
        Schema::connection(Connections::cell())->dropIfExists('core_push_subscriptions');
    }
};
