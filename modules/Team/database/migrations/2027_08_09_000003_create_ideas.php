<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/**
 * Owner's request (Dec 2026): brokers, staff and agents suggest ideas; HQ groups, plans and releases them; whoever asked
 * is told at each step and rewarded with AI credits when it is released. Kept centrally (HQ reads every brokerage's),
 * but a brokerage only ever sees its own people's ideas.
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return Connections::control();
    }

    public function up(): void
    {
        $s = Schema::connection(Connections::control());
        $s->create('ideas', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('user_id');
            $table->string('tenant_name', 150);
            $table->string('user_name', 150);
            $table->string('role', 12); // owner, staff, agent, assistant
            $table->string('title', 160);
            $table->text('body');
            $table->string('page', 200)->nullable(); // where they were when they suggested it
            $table->boolean('may_name')->default(false); // "you can name us" when it is released (opt-in)
            $table->string('status', 12)->default('received'); // received, planned, building, released, declined
            $table->unsignedBigInteger('same_as_id')->nullable()->index(); // grouped under another idea
            $table->string('public_title', 160)->nullable(); // HQ's wording on "What we're building"
            $table->string('hq_note', 500)->nullable(); // shown to whoever asked
            $table->unsignedInteger('credits_given')->default(0);
            $table->dateTime('released_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'same_as_id']);
        });
        $s->create('idea_votes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('idea_id');
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamp('created_at')->nullable();
            $table->unique(['idea_id', 'tenant_id', 'user_id']);
        });
        $s->create('idea_settings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('first_credits')->default(500); // whoever asked first
            $table->unsignedInteger('others_credits')->default(100); // everyone who asked for the same thing
            $table->timestamps();
        });
    }

    public function down(): void
    {
        $s = Schema::connection(Connections::control());
        $s->dropIfExists('idea_settings');
        $s->dropIfExists('idea_votes');
        $s->dropIfExists('ideas');
    }
};
