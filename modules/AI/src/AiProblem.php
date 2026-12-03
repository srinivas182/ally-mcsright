<?php

declare(strict_types=1);

namespace Modules\AI;

/**
 * What to tell people in the back office when an AI request did not work: what to do next, never "unavailable".
 * HQ is told on its own (ai:failure-watch), so people are never asked to report it.
 */
final class AiProblem
{
    public const CREDITS = 'Out of AI credits. Your broker can add more in Settings › Billing › RightAlly credits.';

    public const RETRY = 'The AI didn\'t answer this time. Please press it again; nothing was lost.';

    public const WRITE_YOURSELF = 'The AI didn\'t write a reply this time. Please press it again, or write the reply yourself.';
}
