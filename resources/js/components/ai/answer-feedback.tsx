import { ThumbsDownIcon, ThumbsUpIcon } from 'lucide-react';
import { useState } from 'react';

import { postJson } from '@/lib/http';

/**
 * AI-2: thumbs up or down under an AI answer. One vote per person per answer (a second press changes it); HQ sees the
 * counts per feature in AI › Quality.
 */
export function AnswerFeedback({
    feature,
    refId,
}: {
    feature: string;
    refId?: string | null;
}) {
    const [vote, setVote] = useState<boolean | null>(null);
    const send = (helpful: boolean) => {
        setVote(helpful);
        void postJson('/ai/feedback', {
            feature,
            ref: refId ?? null,
            helpful,
        }).catch(() => setVote(null));
    };
    return (
        <span className="inline-flex items-center gap-1 text-xs text-muted-foreground">
            {vote === null ? (
                <>
                    <span className="sr-only">Was this helpful?</span>
                    <button
                        type="button"
                        className="rounded p-1 hover:bg-muted hover:text-foreground"
                        aria-label="Helpful"
                        title="Helpful"
                        onClick={() => send(true)}
                    >
                        <ThumbsUpIcon className="size-3.5" />
                    </button>
                    <button
                        type="button"
                        className="rounded p-1 hover:bg-muted hover:text-foreground"
                        aria-label="Not helpful"
                        title="Not helpful"
                        onClick={() => send(false)}
                    >
                        <ThumbsDownIcon className="size-3.5" />
                    </button>
                </>
            ) : (
                <span role="status">Thanks for telling us.</span>
            )}
        </span>
    );
}
