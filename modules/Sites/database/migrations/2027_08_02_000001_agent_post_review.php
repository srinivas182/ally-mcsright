<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/**
 * Agent blog (Dec 2026): an agent's post can wait for the broker ("review"), or come back with a note ("returned").
 * Existing posts are untouched (their status stays draft or published).
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return Connections::cell();
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->table('site_posts', function (Blueprint $table): void {
            $table->dateTime('submitted_at')->nullable();
            $table->text('review_note')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->dateTime('reviewed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->table('site_posts', function (Blueprint $table): void {
            $table->dropColumn(['submitted_at', 'review_note', 'reviewed_by', 'reviewed_at']);
        });
    }
};
