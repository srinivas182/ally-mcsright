<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\Connections;

/**
 * TM1: the Basic agent plan's description on the pricing page said "Back office"; brokers call it transaction management.
 * Only the untouched starter wording changes: a description HQ has edited is left exactly as it is.
 */
return new class extends Migration
{
    private const OLD = 'Back office, CRM, deals, forms and e-sign.';

    private const NEW = 'Transaction management, CRM, forms and e-sign.';

    public function getConnection(): ?string
    {
        return Connections::control();
    }

    public function up(): void
    {
        DB::connection($this->getConnection())->table('billing_agent_plans')->where('description', self::OLD)->update(['description' => self::NEW]);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->table('billing_agent_plans')->where('description', self::NEW)->update(['description' => self::OLD]);
    }
};
