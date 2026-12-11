<?php

declare(strict_types=1);

namespace Modules\Roster\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Modules\Roster\Verification\ServiceVerifier;
use Throwable;

/**
 * LV1: downloads the licence lists states publish for free and loads them, every day, so licences given at sign-up
 * (and agents' licences) are checked automatically. Texas: TREC's broker and sales agent list on the Texas Open Data
 * Portal (updated daily). Florida: DBPR's real estate sales associates and brokers list (updated weekly). A state that
 * fails to download keeps its last list.
 */
final class SyncLicenceData extends Command
{
    /** state => [url, columns by position or null to find them by name] */
    public const SOURCES = [
        'TX' => ['https://data.texas.gov/api/views/s7ft-44qi/rows.csv?accessType=DOWNLOAD', null],
        // DBPR's layout (no header row): 1 licensee name, 11 licence number, 12 primary status, 16 expiration date.
        'FL' => ['https://www2.myfloridalicense.com/sto/file_download/extracts/REALESTATE2501LICENSE_1.csv', ['number' => 11, 'name' => 1, 'status' => 12, 'expires' => 16]],
    ];

    /**
     * Dec 2026 (owner: Florida company licenses like CQ1034561 weren't recognised): files added to a state's list after
     * its main file. Florida publishes its real estate corporations separately, in the same layout.
     *
     * @var array<string, list<array{0: string, 1: array{number: int, name: int, status: int, expires: int|null}, 2: string}>>
     */
    public const EXTRA = [
        'FL' => [['https://www2.myfloridalicense.com/sto/file_download/extracts/RealEstateCorpLicense.csv', ['number' => 11, 'name' => 1, 'status' => 12, 'expires' => 16], 'CQ']],
    ];

    protected $signature = 'roster:licence-sync {--state= : Only this state}';

    protected $description = 'Download and load the public license lists states publish (Texas, Florida)';

    public function handle(): int
    {
        $only = strtoupper((string) $this->option('state'));
        $failed = 0;
        foreach (self::SOURCES as $state => [$url, $columns]) {
            if ($only !== '' && $only !== $state) {
                continue;
            }
            $tmp = (string) tempnam(sys_get_temp_dir(), 'lic');
            try {
                Http::timeout(600)->withHeaders(['User-Agent' => 'RightAlly license check'])->sink($tmp)->get($url)->throw();
                $n = ServiceVerifier::loadFile($state, $tmp, $columns);
                $n > 0 ? $this->info("{$state}: {$n} licenses loaded.") : $this->warn("{$state}: the file had no licenses; the last list is kept.");
                $failed += $n > 0 ? 0 : 1;
                foreach ($n > 0 ? (self::EXTRA[$state] ?? []) : [] as [$extraUrl, $extraColumns, $prefix]) {
                    $extra = (string) tempnam(sys_get_temp_dir(), 'lic');
                    try {
                        Http::timeout(600)->withHeaders(['User-Agent' => 'RightAlly license check'])->sink($extra)->get($extraUrl)->throw();
                        $this->info("{$state}: company licenses added ({$prefix}); ".ServiceVerifier::loadFile($state, $extra, $extraColumns, $prefix).' licenses in all.');
                    } catch (Throwable $e) {
                        $this->warn("{$state}: could not download the company licenses ({$e->getMessage()}).");
                    } finally {
                        @unlink($extra);
                    }
                }
            } catch (Throwable $e) {
                $failed++;
                $this->warn("{$state}: could not download the license list ({$e->getMessage()}); the last list is kept.");
            } finally {
                @unlink($tmp);
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
