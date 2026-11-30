<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/** CT5: who took a stock photo and where it came from, shown under it on the website. Empty for uploads. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(Connections::cell())->table('site_media', function (Blueprint $table): void {
            $table->json('credit')->nullable()->after('alt');
        });
    }

    public function down(): void
    {
        Schema::connection(Connections::cell())->table('site_media', function (Blueprint $table): void {
            $table->dropColumn('credit');
        });
    }
};
