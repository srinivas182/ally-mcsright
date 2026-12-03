<?php

declare(strict_types=1);

namespace Modules\AI\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\AI\Assistant\AssistantFiles;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Attributes\CrossTenantAccess;

/** Daily: "Your AI Assistant" conversations are kept 30 days, then deleted (specs/know/03); attached files a day. */
#[CrossTenantAccess('Delete assistant conversations older than 30 days for every brokerage')]
final class PruneAssistant extends Command
{
    protected $signature = 'ai:assistant-prune';

    protected $description = 'Delete Your AI Assistant conversations older than 30 days and attached files older than a day';

    public function handle(): int
    {
        $n = DB::connection(Connections::cell())->table('ai_assistant_turns')->where('created_at', '<', now()->subDays(30))->delete();
        $this->info("{$n} turn(s) deleted.");
        // Files attached in the assistant: kept a day for a skill to file them on a deal, then removed.
        $disk = Storage::disk('local');
        $files = 0;
        foreach ($disk->allFiles('assistant') as $path) {
            if ($disk->lastModified($path) < now()->subHours(AssistantFiles::KEEP_HOURS)->getTimestamp()) {
                $disk->delete($path);
                $files++;
            }
        }
        $this->info("{$files} attached file(s) removed.");

        return self::SUCCESS;
    }
}
