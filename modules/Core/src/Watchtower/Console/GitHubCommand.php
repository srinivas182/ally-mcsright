<?php

declare(strict_types=1);

namespace Modules\Core\Watchtower\Console;

use Illuminate\Console\Command;
use Modules\Core\Watchtower\GitHubIssues;

/** Every 10 minutes (Dec 2026): copy serious problems to GitHub issues, and close or reopen them as Watchtower sees fit. */
final class GitHubCommand extends Command
{
    protected $signature = 'watchtower:github';

    protected $description = 'Copy serious Watchtower problems to GitHub issues (when a token is set)';

    public function handle(GitHubIssues $issues): int
    {
        if (! GitHubIssues::enabled()) {
            $this->line('Not set up: add WATCHTOWER_GITHUB_TOKEN to .env to turn this on.');

            return self::SUCCESS;
        }
        $done = $issues->sync();
        $this->info("Opened {$done['opened']}, closed {$done['closed']}, reopened {$done['reopened']} issue(s).");

        return self::SUCCESS;
    }
}
