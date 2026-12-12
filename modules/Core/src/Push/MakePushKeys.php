<?php

declare(strict_types=1);

namespace Modules\Core\Push;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

/** Dec 2026: makes the push keys once and writes them into .env (never printed). Then redeploy. */
final class MakePushKeys extends Command
{
    protected $signature = 'push:keys {--env= : The .env file to write to (default: the app\'s .env)} {--lines : Only print the two .env lines (to append to the server\'s .env)}';

    protected $description = 'Create the keys for phone and computer alerts and save them in .env';

    public function handle(): int
    {
        if ($this->option('lines')) {
            $keys = VAPID::createVapidKeys();
            $this->line("WEBPUSH_PUBLIC_KEY={$keys['publicKey']}\nWEBPUSH_PRIVATE_KEY={$keys['privateKey']}");

            return self::SUCCESS;
        }
        $path = (string) ($this->option('env') ?: base_path('.env'));
        $env = is_file($path) ? (string) file_get_contents($path) : '';
        if (preg_match('/^WEBPUSH_PUBLIC_KEY=.+$/m', $env) === 1) {
            $this->info('Push keys are already set. Nothing changed.');

            return self::SUCCESS;
        }
        $keys = VAPID::createVapidKeys();
        file_put_contents($path, rtrim($env)."\nWEBPUSH_PUBLIC_KEY={$keys['publicKey']}\nWEBPUSH_PRIVATE_KEY={$keys['privateKey']}\n");
        $this->info('Push keys saved in '.$path.'. Redeploy (or restart the app) to use them.');

        return self::SUCCESS;
    }
}
