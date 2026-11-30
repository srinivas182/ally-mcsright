<?php

declare(strict_types=1);

namespace Modules\Marketing\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Marketing\Content\HqCover;

/** CT5: finds a stock photo for one of RightAlly's own posts, on the queue (searching and downloading take a moment). */
final class AddHqCover implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 2;

    public int $timeout = 120;

    public function __construct(public readonly string $locale, public readonly string $slug, public readonly string $city = '')
    {
        $this->afterCommit();
    }

    public function handle(HqCover $covers): void
    {
        $covers->add($this->locale, $this->slug, $this->city);
    }
}
