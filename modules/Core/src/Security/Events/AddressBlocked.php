<?php

declare(strict_types=1);

namespace Modules\Core\Security\Events;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Events\Dispatchable;

/** SEC1: an internet address was blocked for attacking RightAlly (automatically, or by HQ when $by is set). */
final class AddressBlocked
{
    use Dispatchable;

    public function __construct(public readonly string $ip, public readonly string $reason, public readonly CarbonImmutable $until, public readonly ?int $by = null) {}
}
