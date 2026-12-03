<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/**
 * Thumbs up or down on any AI answer (AI-2): which feature, helpful or not, and an optional short reason. The answer
 * itself is not copied here; HQ sees counts per feature in AI › Quality.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(Connections::cell())->create('ai_answer_feedback', function (Blueprint $table): void {
            $table->id();
            $table->tenant();
            $table->string('feature_key', 80);
            $table->string('ref', 80)->nullable(); // the answer: an assistant turn, a website chat message …
            $table->unsignedBigInteger('user_id')->nullable(); // null for website visitors
            $table->boolean('helpful');
            $table->string('reason', 300)->nullable();
            $table->dateTime('created_at');
            $table->unique(['tenant_id', 'feature_key', 'ref', 'user_id'], 'ai_feedback_once');
            $table->index(['tenant_id', 'feature_key', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::connection(Connections::cell())->dropIfExists('ai_answer_feedback');
    }
};
