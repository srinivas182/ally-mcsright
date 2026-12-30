<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Modules\Forms\Console\TrecSetup;

/*
| QA 28 Dec 2026 (Story 6 #13–#15, #30–#35): TREC forms already added get today's box mapping (survey days and payer,
| disclosure days, As Is, the water disclosure, exclusions, the Non-Realty Items Addendum box, notices, license numbers,
| and the loan term and rate limits on the financing addendum). Runs once, on the deploy that brings it, with the PDFs
| already stored (no download). Contracts already prepared keep the boxes they were made with.
*/
return new class extends Migration
{
    public function up(): void
    {
        rescue(fn () => TrecSetup::remap(), null, true);
    }

    public function down(): void
    {
        // Nothing to undo: the forms keep their boxes.
    }
};
