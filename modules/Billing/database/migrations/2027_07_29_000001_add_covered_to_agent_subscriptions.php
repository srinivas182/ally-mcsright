<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/** B4: an agent's seat covered by the brokerage's package (no card, nothing charged to anyone). */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return Connections::cell();
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->table('billing_agent_subscriptions', function (Blueprint $table): void {
            $table->boolean('covered')->default(false);
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->table('billing_agent_subscriptions', function (Blueprint $table): void {
            $table->dropColumn('covered');
        });
    }
};
