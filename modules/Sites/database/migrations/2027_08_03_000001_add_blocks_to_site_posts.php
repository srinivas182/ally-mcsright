<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/**
 * Blog block editor (Dec 2026): the blocks a post was built from, for editing. The post itself stays in `body`
 * (Markdown), so existing posts are unchanged and open as blocks read from it.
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
            $table->json('blocks')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->table('site_posts', function (Blueprint $table): void {
            $table->dropColumn('blocks');
        });
    }
};
