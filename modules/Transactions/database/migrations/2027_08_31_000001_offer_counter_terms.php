<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/* QA 30 Dec 2026 (B192): the seller's counter terms are kept on the offer, with or without a counter-offer form. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(Connections::cell())->table('tx_offers', function (Blueprint $table): void {
            $table->json('counter_terms')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection(Connections::cell())->table('tx_offers', function (Blueprint $table): void {
            $table->dropColumn('counter_terms');
        });
    }
};
