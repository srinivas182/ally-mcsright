<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Support\Connections;
use Modules\Crm\Booking\Availability;

/**
 * Existing portals get what new ones get (owner's rule, Dec 2026): every active owner and agent who has never set
 * their booking hours gets the starter hours (Mon–Fri 9–5, 30-minute slots), as new people do since #455, and the
 * same notice telling them how to change them. Anyone who already set hours is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection(Connections::cell());
        $people = $db->table('users')->whereIn('kind', ['owner', 'agent'])->where('status', 'active')->whereNull('deleted_at')->get(['id', 'tenant_id']);
        foreach ($people as $p) {
            if ($db->table('agent_availability')->where('tenant_id', $p->tenant_id)->where('user_id', $p->id)->exists()) {
                continue;
            }
            $db->table('agent_availability')->insert(['tenant_id' => $p->tenant_id, 'user_id' => $p->id, 'enabled' => true, 'hours' => json_encode(Availability::STARTER_HOURS),
                'slot_minutes' => 30, 'notice_hours' => 2, 'created_at' => now(), 'updated_at' => now()]);
            $db->table('user_notices')->insert(['ulid' => (string) Str::ulid(), 'tenant_id' => $p->tenant_id, 'user_id' => $p->id, 'type' => 'booking_started',
                'title' => 'Website visitors can book you Mon–Fri, 9am–5pm',
                'body' => 'Calls and showings only go in open times. Change your hours, or connect your Google or Microsoft calendar so busy times are skipped.',
                'url' => '/settings/availability', 'urgent' => false, 'email_pending' => false, 'read_at' => null, 'created_at' => now()]);
        }
    }

    public function down(): void
    {
        // Hours people now have are theirs to change: not taken away.
    }
};
