import { router } from '@inertiajs/react';
import { useState } from 'react';

import { Button } from '@/components/ui/button';

/**
 * Reject and refund (Dec 2026): for the rare case found after payment (the license isn't theirs). Asks for the reason
 * (it goes in the email to them), says exactly what will happen, and only then sends.
 */
export function RejectRefund({
    url,
    who,
    what,
    onDone,
}: {
    url: string;
    who: string;
    what: string;
    onDone?: () => void;
}) {
    const [reason, setReason] = useState('');
    const [sending, setSending] = useState(false);

    return (
        <div className="grid gap-2 rounded-md border border-destructive/40 bg-destructive/5 p-3 text-sm">
            <p>
                <strong>Reject and refund {who}?</strong> {what} This can't be
                undone.
            </p>
            <label className="grid gap-1">
                Why (we include this in the email to them)
                <textarea
                    className="min-h-16 rounded-md border bg-background p-2"
                    value={reason}
                    maxLength={300}
                    onChange={(e) => setReason(e.target.value)}
                />
            </label>
            <div className="flex flex-wrap gap-2">
                <Button
                    size="sm"
                    variant="destructive"
                    disabled={reason.trim().length < 5 || sending}
                    onClick={() => {
                        setSending(true);
                        router.post(
                            url,
                            { reason },
                            {
                                preserveScroll: true,
                                onFinish: () => setSending(false),
                                onSuccess: () => onDone?.(),
                            },
                        );
                    }}
                >
                    {sending ? 'Working…' : 'Reject and refund'}
                </Button>
                {onDone && (
                    <Button size="sm" variant="ghost" onClick={onDone}>
                        Keep them
                    </Button>
                )}
            </div>
        </div>
    );
}
