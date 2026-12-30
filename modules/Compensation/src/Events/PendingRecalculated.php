<?php

declare(strict_types=1);

namespace Modules\Compensation\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * QA 30 Dec 2026 (B201): a pending calculation was redone (the cap moved when another deal closed). Whatever points
 * at the old one (a deal) moves to the new one.
 */
final class PendingRecalculated
{
    use Dispatchable;

    public function __construct(public readonly int $tenantId, public readonly int $previousId, public readonly int $currentId, public readonly string $dealRef) {}
}
