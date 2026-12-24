<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/**
 * SEC1 (24 Dec 2026): internet addresses blocked for attacking RightAlly (trap addresses, password guessing), how long
 * for and why. HQ can see, add and lift them. One table for every brokerage: an attacker is blocked everywhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(Connections::control())->create('security_blocks', function (Blueprint $table): void {
            $table->id();
            $table->string('ip', 45)->unique();
            $table->string('reason', 160);
            $table->unsignedInteger('hits')->default(0); // requests refused while blocked
            $table->dateTime('until')->index();
            $table->unsignedBigInteger('blocked_by')->nullable(); // an HQ staff member; null when automatic
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection(Connections::control())->dropIfExists('security_blocks');
    }
};
