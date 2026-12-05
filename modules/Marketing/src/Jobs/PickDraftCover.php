<?php

declare(strict_types=1);

namespace Modules\Marketing\Jobs;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Marketing\Content\DraftCard;

/**
 * Dec 2026: a brokerage's AI blog draft gets its photo while it waits for approval, so the broker sees the title, the
 * text, the photo and the social media wording together on one card. Runs as the brokerage (queued in its context).
 */
final class PickDraftCover implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public readonly string $draftUlid, public readonly ?int $byUserId = null)
    {
        $this->afterCommit();
    }

    public function handle(DraftCard $cards): void
    {
        $cards->pickPhoto($this->draftUlid, $this->byUserId !== null ? User::query()->find($this->byUserId) : null);
    }
}
