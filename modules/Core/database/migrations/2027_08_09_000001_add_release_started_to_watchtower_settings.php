<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/** Owner's request (Dec 2026): problems not seen for a day after a new release are marked fixed by it, so Watchtower knows when each release started. */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return Connections::control();
    }

    public function up(): void
    {
        Schema::connection(Connections::control())->table('watchtower_settings', function (Blueprint $table): void {
            $table->string('release', 40)->nullable();
            $table->dateTime('release_started_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection(Connections::control())->table('watchtower_settings', function (Blueprint $table): void {
            $table->dropColumn(['release', 'release_started_at']);
        });
    }
};
