<?php

declare(strict_types=1);

namespace Modules\Sites\Agents;

use Carbon\CarbonInterface;
use Modules\Crm\Models\Lead;

/** B3: enquiries made on an agent's page that went to the broker because the agent isn't on RightAlly (or has no seat). */
final class AgentLeads
{
    public static function since(string $path, CarbonInterface $since): int
    {
        return Lead::query()->where('created_at', '>=', $since)->where('landing_url', 'like', '%'.$path)->count();
    }
}
