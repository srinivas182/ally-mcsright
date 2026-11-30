<?php

declare(strict_types=1);

namespace Modules\Marketing\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Marketing\Content\Publisher;

/** CT3: tells search engines (and the older share service) about a post at the time it goes live, not before. */
final class Announce implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 2;

    public function __construct(public readonly string $url, public readonly string $title, public readonly string $summary, public readonly bool $share,
        public readonly bool $perHost)
    {
        $this->afterCommit();
    }

    public function handle(Publisher $publisher): void
    {
        $publisher->announce($this->url, $this->title, $this->summary, $this->share, $this->perHost);
    }
}
