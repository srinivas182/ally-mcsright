import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';

type Auto = { on: boolean; blocked: string | null; since: string | null };

/**
 * CT2: "Publish automatically" for one AI writer. Off until switched on; it unlocks only once the writer is trusted,
 * the person ticks that they supervise what is published, and confirms their password (asked over the page). While it
 * is on, each day's post goes live after passing every check, and they get an email with the links.
 */
export function AutoPublishCard({
    url,
    auto,
    canChange,
    terms,
    who,
}: {
    url: string;
    auto: Auto;
    canChange: boolean;
    terms: string;
    who: string;
}) {
    const [accept, setAccept] = useState(false);
    const errors = usePage().props.errors as Record<string, string>;
    const send = (on: boolean) =>
        router.post(url, { on, accept }, { preserveScroll: true });
    const since = auto.since
        ? new Date(auto.since.replace(' ', 'T') + 'Z').toLocaleDateString(
              undefined,
              { month: 'long', day: 'numeric', year: 'numeric' },
          )
        : null;

    return (
        <section className="grid gap-3 rounded-lg border p-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="text-lg font-medium">Publish automatically</h3>
                {auto.on && auto.blocked === null && (
                    <Badge>On since {since}</Badge>
                )}
                {auto.on && auto.blocked !== null && (
                    <Badge variant="destructive">On hold</Badge>
                )}
                {!auto.on && <Badge variant="secondary">Off</Badge>}
            </div>
            <p className="text-muted-foreground">
                Each day&apos;s post goes live without waiting for approval, but
                only after it passes the fair housing, facts and lookalike
                checks. You get an email with the links each day, and you can
                take any post down.
            </p>
            {auto.blocked !== null && (
                <p className="text-base">
                    {auto.on ? 'On hold. ' : ''}
                    {auto.blocked}
                </p>
            )}
            {!canChange && (
                <p className="text-base">Only {who} can change this.</p>
            )}
            {canChange && auto.on && (
                <div>
                    <Button variant="outline" onClick={() => send(false)}>
                        Switch off: I&apos;ll approve each post
                    </Button>
                </div>
            )}
            {canChange && !auto.on && auto.blocked === null && (
                <div className="grid gap-3">
                    <label className="flex items-start gap-3 text-base">
                        <input
                            type="checkbox"
                            className="mt-1 size-5"
                            checked={accept}
                            onChange={(e) => setAccept(e.target.checked)}
                        />
                        <span>{terms}</span>
                    </label>
                    {errors?.accept && (
                        <p className="text-destructive">{errors.accept}</p>
                    )}
                    {errors?.auto && (
                        <p className="text-destructive">{errors.auto}</p>
                    )}
                    <div>
                        <Button disabled={!accept} onClick={() => send(true)}>
                            Switch on automatic publishing
                        </Button>
                    </div>
                    <p className="text-sm text-muted-foreground">
                        You will be asked for your password.
                    </p>
                </div>
            )}
        </section>
    );
}
