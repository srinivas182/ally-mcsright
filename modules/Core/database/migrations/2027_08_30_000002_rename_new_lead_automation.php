<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\Connections;

/*
| QA 28 Dec 2026 (FB-34): the ready-made automation only makes a call task, so its old name ("follow-up and a call
| task") promised more than it does. Copies still carrying exactly the old name get the new one. Nothing else about
| them changes (steps, trigger, on or off), and an automation the brokerage renamed keeps its own name.
*/
return new class extends Migration
{
    private const OLD = 'New website lead: follow-up and a call task';

    private const NEW = 'New website lead: a call task today';

    public function up(): void
    {
        rescue(fn () => DB::connection(Connections::cell())->table('workflows')->where('name', self::OLD)->update(['name' => self::NEW]), null, true);
    }

    public function down(): void
    {
        rescue(fn () => DB::connection(Connections::cell())->table('workflows')->where('name', self::NEW)->update(['name' => self::OLD]), null, true);
    }
};
