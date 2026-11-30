<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/** CT5: the top picture of RightAlly's own blog posts (a stock photo with its credit), also shown when shared. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(Connections::control())->table('marketing_posts', function (Blueprint $table): void {
            $table->json('cover')->nullable()->after('body');
        });
    }

    public function down(): void
    {
        Schema::connection(Connections::control())->table('marketing_posts', function (Blueprint $table): void {
            $table->dropColumn('cover');
        });
    }
};
