<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\Connections;
use Modules\Transactions\Models\Deal;

/**
 * QA 28 Dec (Story 7 #5, #6, #12): addresses saved with a comma or spaces at the end ("4512 Evergreen Street,") are
 * tidied once, so offer pages, emails and statements read cleanly. New addresses are tidied as they are saved.
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return Connections::cell();
    }

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        $db->table('tx_deals')->select(['id', 'street', 'city'])->orderBy('id')->chunkById(500, function ($rows) use ($db): void {
            foreach ($rows as $r) {
                $street = Deal::tidy((string) $r->street);
                $city = $r->city !== null ? Deal::tidy((string) $r->city) : null;
                if ($street !== (string) $r->street || $city !== $r->city) {
                    $db->table('tx_deals')->where('id', $r->id)->update(['street' => $street, 'city' => $city]);
                }
            }
        });
    }

    public function down(): void
    {
        // Nothing to undo: only stray commas and spaces were removed.
    }
};
