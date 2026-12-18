<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/** UX2: the numbers each person keeps on their dashboard ("Your numbers"). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(Connections::cell())->create('dashboard_numbers', function (Blueprint $table): void {
            $table->id();
            $table->tenant();
            $table->unsignedBigInteger('user_id');
            $table->string('measure', 40);
            $table->string('period', 10);
            $table->string('whose', 10)->default('all');
            $table->unsignedBigInteger('agent_id')->nullable();
            $table->decimal('goal', 14, 2)->nullable();
            $table->string('show', 10)->default('number');
            $table->string('seen_by', 10)->default('me');
            $table->unsignedSmallInteger('position')->default(1);
            $table->timestamps();
            $table->index(['tenant_id', 'user_id', 'position'], 'dashboard_numbers_user_idx');
            $table->index(['tenant_id', 'seen_by'], 'dashboard_numbers_shared_idx');
        });
    }

    public function down(): void
    {
        Schema::connection(Connections::cell())->dropIfExists('dashboard_numbers');
    }
};
