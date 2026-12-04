<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/**
 * B3: what kind of license each record is (sales agent, broker, company) and who sponsors it (the firm or broker an
 * agent works under, from the state's list), so a brokerage sees the agents licensed under it. Plus where each
 * state's list came from (downloaded every day, or uploaded by HQ).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(Connections::control())->table('licence_records', function (Blueprint $table): void {
            $table->string('type', 12)->nullable();
            $table->string('sponsor', 40)->nullable();
            $table->index(['state', 'sponsor'], 'licence_records_sponsor_idx');
        });
    }

    public function down(): void
    {
        Schema::connection(Connections::control())->table('licence_records', function (Blueprint $table): void {
            $table->dropIndex('licence_records_sponsor_idx');
            $table->dropColumn(['type', 'sponsor']);
        });
    }
};
