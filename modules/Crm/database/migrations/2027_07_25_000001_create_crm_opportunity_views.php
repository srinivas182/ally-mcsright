<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/** OP2: saved views on CRM › Opportunities ("My hot buyers"): a name and the filters, for one person or the team. */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return Connections::cell();
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('crm_opportunity_views', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->tenant();
            $table->unsignedBigInteger('owner_user_id');
            $table->string('name', 80);
            $table->json('filters');
            $table->boolean('shared')->default(false);
            $table->timestamps();
            $table->index(['tenant_id', 'owner_user_id'], 'crm_opp_views_owner_idx');
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('crm_opportunity_views');
    }
};
