<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Broker feedback (Dec 2026): many agents go by another name than the one on their license. first_name/last_name stay
 * the name they go by (website, marketing, emails); legal_name is the name on their license (taxes, 1099s, compliance).
 * Empty when the two are the same.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('legal_name', 150)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('legal_name'));
    }
};
