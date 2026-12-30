<?php

declare(strict_types=1);

namespace Modules\Forms\Console;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Attributes\CrossTenantAccess;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use Modules\Forms\Library\FieldMapper;
use Modules\Forms\Library\FillableFields;
use Modules\Forms\Library\Libraries;
use Modules\Forms\Library\TrecLibrary;
use Throwable;

/**
 * Dec 2026: gives every Texas brokerage, new and existing, TREC's forms for the contract assistant (the resale
 * contract, its common addenda and the temporary leases), read from TREC's website. A brokerage that already added a
 * form itself keeps its own. "--check" only reads TREC's website and lists what it found, changing nothing.
 */
#[CrossTenantAccess('Add TREC forms to every Texas brokerage')]
final class TrecSetup extends Command
{
    protected $signature = 'forms:trec-setup {--check : Only list the forms found on TREC\'s website} {--tenant= : One brokerage (its slug)}
        {--remap : Place the boxes of TREC forms already added again (what fills each box, who signs); changes made by hand to their boxes are replaced}';

    protected $description = 'Add TREC\'s contract forms to Texas brokerages, and move them to TREC\'s newest editions';

    /** The forms the contract assistant uses, by words in their names. */
    public const NEEDED = [['four family residential contract', 'trec 20-'], ['condominium contract', 'trec 30-'], ['third party financing', 'trec 40-'],
        ['trec 36-', 'addendum for property subject to mandatory membership'], ['lead-based paint', 'lead based paint', 'trec 56-', 'trec op-l'],
        ['sale of other property', 'trec 10-'], ['non-realty items', 'trec op-m'], ['buyer\'s temporary', 'buyers temporary', 'trec 16-'], ['seller\'s temporary', 'sellers temporary', 'trec 15-']];

    public function handle(TenantContext $tenants): int
    {
        try {
            $catalog = app(TrecLibrary::class)->catalog();
        } catch (Throwable $e) {
            $this->error('Could not read TREC\'s website: '.$e->getMessage());

            return self::FAILURE;
        }
        if ($this->option('check')) {
            $this->table(['Form', 'Edition', 'Needed by the contract assistant'], array_map(fn (array $f): array => [$f['name'], $f['edition'], self::needed($f['name']) ? 'yes' : ''], $catalog));
            $missing = array_filter(self::NEEDED, fn (array $words): bool => ! collect($catalog)->contains(fn (array $f): bool => self::matches($f['name'], $words)));
            $this->line($missing === [] ? 'All forms the contract assistant needs were found.' : 'Not found: '.implode('; ', array_map(fn (array $w): string => $w[0], $missing)));

            return self::SUCCESS;
        }
        $query = Tenant::query()->where('status', 'active')->where('state_code', 'TX');
        if (is_string($this->option('tenant'))) {
            $query->where('slug', $this->option('tenant'));
        }
        $added = 0;
        if ($this->option('remap')) {
            foreach ($query->cursor() as $tenant) {
                $added += (int) $tenants->runAs($tenant, fn (): int => self::remap());
            }
            $this->info("{$added} TREC form(s) mapped again.");

            return self::SUCCESS;
        }
        foreach ($query->cursor() as $tenant) {
            $added += (int) $tenants->runAs($tenant, fn (): int => $this->setUp($tenant));
        }
        $this->info("{$added} form(s) added.");

        return self::SUCCESS;
    }

    private function setUp(Tenant $tenant): int
    {
        $owner = User::query()->where('kind', UserKind::Owner)->where('status', UserStatus::Active)->orderBy('id')->first();
        if ($owner === null) {
            return 0;
        }
        $db = DB::connection(Connections::cell());
        $libraries = app(Libraries::class);
        try {
            $ulid = $db->table('form_libraries')->where('connector', 'trec')->value('ulid') ?? $libraries->connect('trec', null, null, $owner);
            $libraries->sync((string) $ulid);
            $library = $db->table('form_libraries')->where('ulid', $ulid)->first();
            if ($library === null) {
                return 0;
            }
            $own = $db->table('form_templates')->where('active', true)->pluck('name')->map(fn ($n): string => (string) $n)->all();
            $added = 0;
            // QA 18 Dec: a TREC form already added and since replaced by TREC (20-18 → 20-19) moves to the new edition,
            // which carries today's box-by-box mapping. Contracts already made keep the edition they were made on.
            foreach ($db->table('form_library_forms')->where('library_id', $library->id)->whereNotNull('template_id')->whereColumn('edition', '!=', 'template_edition')->get() as $form) {
                if (collect(self::NEEDED)->contains(fn (array $w): bool => self::matches((string) $form->name, $w))) {
                    $libraries->import((int) $form->id, $owner);
                    $added++;
                }
            }
            foreach ($db->table('form_library_forms')->where('library_id', $library->id)->whereNull('template_id')->get() as $form) {
                $words = collect(self::NEEDED)->first(fn (array $w): bool => self::matches((string) $form->name, $w));
                if ($words === null || collect($own)->contains(fn (string $n): bool => self::matches($n, $words))) {
                    continue; // not needed, or the brokerage already has its own copy
                }
                $libraries->import((int) $form->id, $owner);
                $added++;
            }

            return $added;
        } catch (Throwable $e) {
            report($e);
            $this->warn("{$tenant->slug}: ".$e->getMessage());

            return 0;
        }
    }

    /** QA 16 Dec (Lakshmi B018, B019): TREC forms added before the field fixes get today's mapping. */
    public static function remap(): int
    {
        $db = DB::connection(Connections::cell());
        $n = 0;
        $ids = $db->table('form_library_forms')->join('form_libraries', 'form_libraries.id', '=', 'form_library_forms.library_id')
            ->where('form_libraries.connector', 'trec')->whereNotNull('form_library_forms.template_id')->pluck('form_library_forms.template_id');
        foreach ($db->table('form_templates')->whereIn('id', $ids)->get(['id', 'path']) as $t) {
            $pdf = Storage::disk('local')->get((string) $t->path);
            if (! is_string($pdf) || ! str_starts_with($pdf, '%PDF')) {
                continue;
            }
            $fields = FieldMapper::map(FillableFields::read($pdf), Libraries::sizes($pdf), buyerLeft: true);
            if ($fields !== []) {
                $db->table('form_templates')->where('id', $t->id)->update(['fields' => json_encode($fields), 'updated_at' => now()]);
                $n++;
            }
        }

        return $n;
    }

    private static function needed(string $name): bool
    {
        return collect(self::NEEDED)->contains(fn (array $w): bool => self::matches($name, $w));
    }

    /** @param list<string> $words */
    private static function matches(string $name, array $words): bool
    {
        $name = mb_strtolower(str_replace('’', "'", $name));
        foreach ($words as $w) {
            if (str_contains($name, $w)) {
                return true;
            }
        }

        return false;
    }
}
