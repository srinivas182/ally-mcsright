<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

/*
| QA 19 Dec 2026 (Lakshmi B018, B019; Usha 5): TREC forms already added get today's box mapping (the contract, the
| financing and sale-of-other-property addenda box by box; a third signature box in a column is that side's agent, as
| on the lead-based paint addendum). Runs once, on the deploy that brings it, so nobody needs to run a command.
| Contracts already prepared keep the boxes they were made with.
*/
return new class extends Migration
{
    public function up(): void
    {
        rescue(fn () => Artisan::call('forms:trec-setup', ['--remap' => true]), null, true);
    }

    public function down(): void
    {
        // Nothing to undo: the forms keep their boxes.
    }
};
