<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/**
 * CT2: a content desk may publish on its own once it is trusted. Who switched it on, when, and the words they accepted
 * are kept on the desk (and in the audit log); switching it off clears them.
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return Connections::control();
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->table('content_desks', function (Blueprint $table): void {
            $table->unsignedBigInteger('auto_by')->nullable();
            $table->timestamp('auto_at')->nullable();
            $table->string('auto_terms', 300)->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->table('content_desks', function (Blueprint $table): void {
            $table->dropColumn(['auto_by', 'auto_at', 'auto_terms']);
        });
    }
};
