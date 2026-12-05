<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/**
 * CA1 (Dec 2026): the contract assistant's answers for a deal (price, money, dates, the home), kept on the deal so the
 * agent can stop and come back, and so the contract forms are filled from them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(Connections::cell())->table('tx_deals', function (Blueprint $table): void {
            $table->json('contract_answers')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection(Connections::cell())->table('tx_deals', function (Blueprint $table): void {
            $table->dropColumn('contract_answers');
        });
    }
};
