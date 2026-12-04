<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Support\Connections;

/**
 * AP2: appointments are tasks with a time the client knows about: what kind (a call, showing, listing appointment,
 * buyer meeting or other meeting), where, whether the client only asked for it (the agent still has to confirm the
 * time), and when it was called off. Bookings made before this are marked by their titles.
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return Connections::cell();
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->table('crm_tasks', function (Blueprint $table): void {
            $table->string('appointment', 12)->nullable();
            $table->string('location', 200)->nullable();
            $table->boolean('requested')->default(false);
            $table->timestamp('cancelled_at')->nullable();
            $table->index(['tenant_id', 'appointment', 'due_at'], 'crm_tasks_appt_idx');
        });
        $db = DB::connection($this->getConnection());
        foreach (['Call booked from the website' => 'call', 'Showing booked from the website' => 'showing', 'Listing appointment booked from the website' => 'listing'] as $title => $kind) {
            $db->table('crm_tasks')->where('title', $title)->update(['appointment' => $kind]);
        }
        foreach (['A call with %' => 'call', 'A showing with %' => 'showing', 'A listing appointment with %' => 'listing'] as $like => $kind) {
            $db->table('crm_tasks')->whereNull('appointment')->where('title', 'like', $like)->update(['appointment' => $kind]);
        }
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->table('crm_tasks', function (Blueprint $table): void {
            $table->dropIndex('crm_tasks_appt_idx');
            $table->dropColumn(['appointment', 'location', 'requested', 'cancelled_at']);
        });
    }
};
