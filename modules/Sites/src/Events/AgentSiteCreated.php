<?php

declare(strict_types=1);

namespace Modules\Sites\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Story 1: an agent's own website was just created. Other modules can fill it in (the Team module copies the agent's
 * finished profile: photo, title, phone, areas and bio), so an agent who finished their profile first starts with a
 * complete page instead of an empty one.
 */
final class AgentSiteCreated
{
    use Dispatchable;

    public function __construct(public readonly int $siteId, public readonly int $userId) {}
}
