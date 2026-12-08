<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/** Owner's request (Dec 2026): the moments a brokerage's share from its agents reaches half, all and twice its fee; each once. */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return Connections::control();
    }

    public function up(): void
    {
        Schema::connection(Connections::control())->create('billing_partner_milestones', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedSmallInteger('milestone'); // 50, 100 or 200 (% of the monthly fee)
            $table->char('month', 7);
            $table->unsignedInteger('paying_agents');
            $table->bigInteger('share_cents');
            $table->bigInteger('fee_cents');
            $table->dateTime('emailed_at')->nullable();
            $table->dateTime('seen_at')->nullable(); // the owner closed the pop-up
            $table->timestamps();
            $table->unique(['tenant_id', 'milestone']);
        });
    }

    public function down(): void
    {
        Schema::connection(Connections::control())->dropIfExists('billing_partner_milestones');
    }
};
