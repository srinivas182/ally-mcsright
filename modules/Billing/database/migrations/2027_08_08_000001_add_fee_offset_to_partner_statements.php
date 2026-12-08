<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/**
 * Owner's decision (Dec 2026): a brokerage's share from its agents is taken off its RightAlly bill first; only what is
 * left over above the fee is paid out (or carried). offset_cents is the part taken off the bill.
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return Connections::control();
    }

    public function up(): void
    {
        Schema::connection(Connections::control())->table('billing_partner_statements', function (Blueprint $table): void {
            $table->bigInteger('offset_cents')->default(0)->after('payable_cents');
        });
    }

    public function down(): void
    {
        Schema::connection(Connections::control())->table('billing_partner_statements', function (Blueprint $table): void {
            $table->dropColumn('offset_cents');
        });
    }
};
