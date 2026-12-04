<?php

declare(strict_types=1);

namespace Modules\Crm\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** OP1: a pipeline card moved to another stage (used to start a stage's plan, and the transaction at "Under contract"). */
final class OpportunityStageChanged
{
    use Dispatchable;

    public function __construct(public readonly int $tenantId, public readonly int $opportunityId, public readonly int $fromStageId, public readonly int $toStageId, public readonly ?int $byUserId) {}
}
