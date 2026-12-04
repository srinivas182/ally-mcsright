<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/** OP3: what happens when a card enters a stage: a task for its agent (due in so many days) and/or a follow-up plan. */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return Connections::cell();
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->table('crm_stages', function (Blueprint $table): void {
            $table->string('entry_task', 160)->nullable();
            $table->unsignedTinyInteger('entry_task_days')->default(0);
            $table->unsignedBigInteger('entry_plan_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->table('crm_stages', function (Blueprint $table): void {
            $table->dropColumn(['entry_task', 'entry_task_days', 'entry_plan_id']);
        });
    }
};
