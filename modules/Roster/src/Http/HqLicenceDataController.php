<?php

declare(strict_types=1);

namespace Modules\Roster\Http;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Support\Connections;
use Modules\Roster\Console\SyncLicenceData;
use Modules\Roster\Verification\ServiceVerifier;

/**
 * B3: HQ › License data. Each state's list of licensees, which checks licenses at sign-up and shows a brokerage the
 * agents licensed under it. Texas and Florida download by themselves every day; for other states HQ uploads the list
 * the state sells (Louisiana's roster, Alabama's list request): comma, tab, semicolon or pipe separated, with a header
 * row naming at least the license number and status columns.
 */
final class HqLicenceDataController
{
    public function index(): Response
    {
        $db = DB::connection(Connections::control());
        $loaded = $db->table('licence_records')->select('state', DB::raw('count(*) as n'), DB::raw('max(loaded_at) as at'), DB::raw('sum(case when sponsor is not null then 1 else 0 end) as sponsored'))
            ->groupBy('state')->get()->keyBy('state');
        $states = $db->table('idx_states')->orderBy('name')->get(['code', 'name', 'enabled']);

        return Inertia::render('hq/licence-data', [
            'states' => $states->map(fn (object $s): array => ['code' => (string) $s->code, 'name' => (string) $s->name, 'enabled' => (bool) $s->enabled,
                'records' => (int) ($loaded[$s->code]->n ?? 0), 'loaded_at' => isset($loaded[$s->code]) ? (string) (Cache::get('licence-loaded:'.$s->code) ?? $loaded[$s->code]->at) : null,
                'sponsors' => (int) ($loaded[$s->code]->sponsored ?? 0) > 0, 'daily' => isset(SyncLicenceData::SOURCES[(string) $s->code])])->values(),
            'arello' => ServiceVerifier::arello() !== null,
        ]);
    }

    public function upload(Request $request): RedirectResponse
    {
        $data = $request->validate(['state' => ['required', 'string', 'size:2', 'alpha'], 'file' => ['required', 'file', 'max:204800', 'mimetypes:text/plain,text/csv,application/csv,application/vnd.ms-excel,text/tab-separated-values,application/octet-stream']]);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);
        $state = strtoupper((string) $data['state']);
        $n = ServiceVerifier::loadFile($state, (string) $file->getRealPath());
        $user = $request->user();
        app(AuditLogger::class)->record('roster.licence_data.uploaded', metadata: ['state' => $state, 'records' => $n, 'by' => $user instanceof User ? $user->id : null], severity: 'notice', label: $state);
        Inertia::flash('toast', $n > 0
            ? ['type' => 'success', 'message' => number_format($n).' licenses loaded for '.$state.'. Sign-ups there are now checked automatically.']
            : ['type' => 'error', 'message' => 'Nothing was loaded: the file needs a header row with the license number and status columns. The earlier list is kept.']);

        return back();
    }
}
