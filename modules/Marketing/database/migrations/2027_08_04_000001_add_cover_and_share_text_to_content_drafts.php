<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/**
 * Dec 2026: one approval card shows everything that will go out. A brokerage draft gets its photo while it waits
 * for approval (the broker sees it and can change it), and the social media wording can be edited before approving.
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return Connections::control();
    }

    public function up(): void
    {
        Schema::connection(Connections::control())->table('content_drafts', function (Blueprint $t): void {
            $t->string('cover', 26)->nullable(); // the website's media item (its ulid) chosen as the post's photo
            $t->text('share_text')->nullable(); // the social media wording, when the broker changed it
        });
    }

    public function down(): void
    {
        Schema::connection(Connections::control())->table('content_drafts', fn (Blueprint $t) => $t->dropColumn(['cover', 'share_text']));
    }
};
