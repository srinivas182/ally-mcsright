<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\Connections;

/**
 * Existing portals get what new ones get (owner's rule, Dec 2026): brokerages that saved their own menu get "Our
 * agents" once, before About, Join us, Contact or Blog (or at the end), as every design's standard menu now has it.
 * Not where agent websites are switched off, nor where the menu already links to /agents. They can remove it in the
 * menu builder, and it isn't added again.
 */
return new class extends Migration
{
    public function up(): void
    {
        $db = DB::connection(Connections::cell());
        foreach ($db->table('sites')->where('kind', 'brokerage')->get(['id', 'menus', 'settings']) as $site) {
            $menus = json_decode((string) $site->menus, true);
            $settings = json_decode((string) $site->settings, true);
            $main = is_array($menus) ? ($menus['main'] ?? null) : null;
            if (! is_array($main) || $main === [] || (is_array($settings) && (($settings['agents']['enabled'] ?? true) === false))
                || in_array('/agents', array_map(fn ($m): string => is_array($m) ? (string) ($m['url'] ?? '') : '', $main), true)) {
                continue;
            }
            $at = count($main);
            foreach ($main as $i => $m) {
                if (is_array($m) && in_array((string) ($m['url'] ?? ''), ['/about', '/join-us', '/contact', '/blog'], true)) {
                    $at = $i;
                    break;
                }
            }
            array_splice($main, $at, 0, [['url' => '/agents', 'label' => 'Our agents']]);
            $menus['main'] = array_values($main);
            $db->table('sites')->where('id', $site->id)->update(['menus' => json_encode($menus), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Left in place: the brokerage can remove it in the menu builder.
    }
};
