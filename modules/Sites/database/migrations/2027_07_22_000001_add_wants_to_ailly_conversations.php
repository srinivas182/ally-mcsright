<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/**
 * What the visitor said they are looking for in the website chat (place, price, beds, baths), kept with the chat so
 * the lead it becomes starts with "Looking for: …" for the agent and the contact's AI brief.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(Connections::cell())->table('ailly_conversations', function (Blueprint $table): void {
            $table->json('wants')->nullable()->after('lead_score');
        });
    }

    public function down(): void
    {
        Schema::connection(Connections::cell())->table('ailly_conversations', fn (Blueprint $table) => $table->dropColumn('wants'));
    }
};
