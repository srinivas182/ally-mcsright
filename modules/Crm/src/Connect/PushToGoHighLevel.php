<?php

declare(strict_types=1);

namespace Modules\Crm\Connect;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Modules\Core\Connect\ConnectorKit;

/** Sends one note, stage or deal status to GoHighLevel (owner's request, Dec 2026); safe to repeat. */
final class PushToGoHighLevel implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public readonly int $connectionId, public readonly string $entity, public readonly int $localId)
    {
        $this->afterCommit();
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('ghl-push-'.$this->connectionId))->releaseAfter(10)->expireAfter(120)];
    }

    public function handle(ConnectorKit $kit, GoHighLevel $driver): void
    {
        $c = $kit->connection($this->connectionId);
        if ($c === null || ! in_array($this->entity, ['note', 'stage', 'deal'], true)) {
            return;
        }
        $driver->push($c, $this->entity, $this->localId);
    }
}
