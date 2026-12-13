<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/** Dec 2026, control database: the GitHub issue each serious Watchtower problem was copied to (Watchtower\GitHubIssues). */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return Connections::control();
    }

    public function up(): void
    {
        Schema::connection(Connections::control())->table('watchtower_incidents', function (Blueprint $table): void {
            $table->unsignedInteger('github_issue')->nullable();
            $table->boolean('github_open')->default(false);
            $table->timestamp('github_synced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection(Connections::control())->table('watchtower_incidents', function (Blueprint $table): void {
            $table->dropColumn(['github_issue', 'github_open', 'github_synced_at']);
        });
    }
};
