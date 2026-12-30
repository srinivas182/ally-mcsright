<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\Connections;

/*
| QA 30 Dec 2026 (B169, B244): RightAlly's figures are asking prices of homes for sale (no sold data). Websites and
| funnels made before today say "what nearby homes have sold for" and "recently sold near you". Only those exact
| ready-made sentences are changed; anything a broker wrote stays as it is.
*/
return new class extends Migration
{
    private const PAGE = ['based on what nearby homes have sold for.' => 'based on the asking prices of homes for sale near you.'];

    private const FUNNEL = ['from homes for sale and recently sold near you.' => 'from the asking prices of homes for sale near you.',
        'could sell for today, from the asking prices' => 'could list for today, from the asking prices'];

    public function up(): void
    {
        rescue(function (): void {
            $db = DB::connection(Connections::cell());
            foreach ($db->table('site_pages')->where('sections', 'like', '%nearby homes have sold for%')->get(['id', 'sections']) as $p) {
                $db->table('site_pages')->where('id', $p->id)->update(['sections' => strtr((string) $p->sections, self::PAGE)]);
            }
            // B254: the note to the owner ("Tell your story here: …") is not published.
            foreach ($db->table('site_pages')->where('sections', 'like', '%Tell your story here%')->get(['id', 'sections']) as $p) {
                $db->table('site_pages')->where('id', $p->id)->update(['sections' => (string) preg_replace('/(\\\\n|\\n)*Tell your story here: when you started, who you help and what makes (your team|you) different\\./', '', (string) $p->sections)]);
            }
            foreach ($db->table('site_funnels')->where('intro', 'like', '%recently sold near you%')->get(['id', 'intro', 'headline']) as $f) {
                $db->table('site_funnels')->where('id', $f->id)->update(['intro' => strtr(strtr((string) $f->intro, self::FUNNEL), self::FUNNEL),
                    'headline' => preg_replace('/^What are homes in (.+) selling for\?$/', 'What are homes in $1 listed for?', (string) $f->headline)]);
            }
        }, null, true);
    }

    public function down(): void {}
};
