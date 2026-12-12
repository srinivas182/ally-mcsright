import { router } from '@inertiajs/react';
import { CalendarClock } from 'lucide-react';
import { useState } from 'react';

import { Button } from '@/components/ui/button';

/** The coming Friday (or next week's, on a Friday or weekend), 9am, in the agent's own time. */
function friday(): string {
    const d = new Date();
    const add = (5 - d.getDay() + 7) % 7 || 7;
    d.setDate(d.getDate() + add);
    const pad = (n: number) => String(n).padStart(2, '0');

    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} 09:00`;
}

/**
 * Dec 2026: after logging a call or a note, one tap for what comes next: a reminder (tomorrow, Friday, next week) or a
 * follow-up plan, so the agent never has to think "what now?".
 */
export function NextStep({
    contactUlid,
    name,
    onDone,
}: {
    contactUlid: string;
    name?: string;
    onDone: () => void;
}) {
    const [busy, setBusy] = useState(false);
    const title = `Follow up with ${name ?? 'them'}`;
    const remind = (due: Record<string, string>) => {
        setBusy(true);
        router.post(
            '/tasks',
            {
                contact: contactUlid,
                title,
                type: 'follow_up',
                remind: true,
                ...due,
            },
            {
                preserveScroll: true,
                onFinish: () => {
                    setBusy(false);
                    onDone();
                },
            },
        );
    };

    return (
        <div
            role="group"
            aria-label="What's next?"
            className="grid gap-2 rounded-md border border-primary/40 bg-primary/5 p-3"
        >
            <p className="flex items-center gap-2 text-sm font-medium">
                <CalendarClock className="size-4" aria-hidden="true" /> Saved.
                What's next?
            </p>
            <div className="flex flex-wrap gap-2">
                <Button
                    size="lg"
                    variant="outline"
                    disabled={busy}
                    onClick={() => remind({ due: 'tomorrow' })}
                >
                    Remind me tomorrow
                </Button>
                <Button
                    size="lg"
                    variant="outline"
                    disabled={busy}
                    onClick={() => remind({ due_at: friday() })}
                >
                    Remind me Friday
                </Button>
                <Button
                    size="lg"
                    variant="outline"
                    disabled={busy}
                    onClick={() => remind({ due: 'next_week' })}
                >
                    Next week
                </Button>
                <Button
                    size="lg"
                    variant="outline"
                    disabled={busy}
                    onClick={() => {
                        onDone();
                        document.getElementById('follow-up')?.scrollIntoView({
                            behavior: 'smooth',
                            block: 'center',
                        });
                    }}
                >
                    Start a follow-up plan
                </Button>
                <Button size="lg" variant="ghost" onClick={onDone}>
                    Nothing for now
                </Button>
            </div>
        </div>
    );
}
