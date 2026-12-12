<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/**
 * Owner's request (Dec 2026): from one photo, several professional studio headshots (the person's own face, only the
 * background and light changed) for them to pick from. The original photo is kept so they can go back to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(Connections::cell())->table('studio_brand_kits', function (Blueprint $table): void {
            $table->string('headshot_original_path', 255)->nullable();
            $table->json('headshot_options')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection(Connections::cell())->table('studio_brand_kits', fn (Blueprint $table) => $table->dropColumn(['headshot_original_path', 'headshot_options']));
    }
};
