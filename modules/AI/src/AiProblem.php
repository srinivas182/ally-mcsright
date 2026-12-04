<?php

declare(strict_types=1);

namespace Modules\AI;

use Modules\AI\Exceptions\InsufficientCredits;

/**
 * What to tell people in the back office when an AI request did not work: what to do next, never "unavailable".
 * HQ is told on its own (ai:failure-watch), so people are never asked to report it.
 */
final class AiProblem
{
    /** Used only when the reason is unknown; prefer credits($e), which says what this person can do. */
    public const CREDITS = 'Out of AI credits. Add more in Settings › Billing › RightAlly credits.';

    /** The out-of-credits message written for the person who ran out (who can add credits, and where). */
    public static function credits(InsufficientCredits $e): string
    {
        return trim($e->getMessage()) !== '' ? $e->getMessage() : self::CREDITS;
    }

    public const RETRY = 'The AI didn\'t answer this time. Please press it again; nothing was lost.';

    public const WRITE_YOURSELF = 'The AI didn\'t write a reply this time. Please press it again, or write the reply yourself.';
}
