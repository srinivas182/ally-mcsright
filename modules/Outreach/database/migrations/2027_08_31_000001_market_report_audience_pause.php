<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/* QA 30 Dec 2026 (B174): a monthly market report shows which list it was started for, and can be paused. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(Connections::cell())->table('outreach_market_reports', function (Blueprint $table): void {
            $table->string('audience_name', 120)->nullable()->after('place');
            $table->dateTime('paused_at')->nullable()->after('unsubscribed_at');
        });
    }

    public function down(): void
    {
        Schema::connection(Connections::cell())->table('outreach_market_reports', function (Blueprint $table): void {
            $table->dropColumn(['audience_name', 'paused_at']);
        });
    }
};
