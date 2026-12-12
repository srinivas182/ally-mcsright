import { Link, router } from '@inertiajs/react';
import { MessageSquareIcon, PhoneIcon } from 'lucide-react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { EmptyState } from '@/components/ui/empty-state';

export type BriefItem = {
    key: string;
    source: string;
    title: string;
    why: string;
    action: string;
    url: string;
    urgency: number;
    stakes_cents: number | null;
    /** Dec 2026: one tap to call or message the person the item is about. */
    reach?: { call: string | null; message: string | null } | null;
};

const dollars = (cents: number) =>
    (cents / 100).toLocaleString('en-US', {
        style: 'currency',
        currency: 'USD',
        maximumFractionDigits: 0,
    });

const when: Record<number, string> = {
    3: 'Now',
    2: 'This week',
    1: 'Good to know',
};

/**
 * The daily brief (specs/core/09): one ranked list of what needs the person, each item with why it matters and a
 * one-click next step. Ranked by what is due now, then the commission at stake.
 */
export function DailyBrief({
    items,
    email,
    morningText = null,
}: {
    items: BriefItem[];
    email: boolean;
    /** SX6: the morning text with today's list (the agent's own opt-in); null where it is not offered. */
    morningText?: boolean | null;
}) {
    return (
        <section className="grid gap-3" aria-labelledby="brief-title">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="brief-title" className="text-lg font-semibold">
                    Your day
                </h2>
                <label className="flex items-center gap-2 text-sm text-muted-foreground">
                    <input
                        type="checkbox"
                        className="size-4"
                        checked={email}
                        onChange={(e) =>
                            router.post(
                                '/brief/email',
                                { on: e.target.checked },
                                { preserveScroll: true },
                            )
                        }
                    />
                    Email it to me at 7am on weekdays
                </label>
                {morningText !== null && (
                    <label className="flex items-center gap-2 text-sm text-muted-foreground">
                        <input
                            type="checkbox"
                            className="size-4"
                            checked={morningText}
                            onChange={(e) =>
                                router.post(
                                    '/brief/morning-text',
                                    { on: e.target.checked },
                                    { preserveScroll: true },
                                )
                            }
                        />
                        Text me my list at 8am on weekdays (reply STOP to stop)
                    </label>
                )}
            </div>
            {items.length === 0 ? (
                <EmptyState
                    title="Nothing needs you right now"
                    description="New leads, replies, deadlines, problems on deals, money and licenses show up here as they need you."
                />
            ) : (
                <ol className="grid gap-2">
                    {items.map((i) => (
                        <li
                            key={i.key}
                            className={`grid gap-1 rounded-lg border p-3 sm:flex sm:items-center sm:justify-between sm:gap-4 ${i.urgency === 3 ? 'border-primary/50' : ''}`}
                        >
                            <div className="grid gap-1">
                                <p className="flex flex-wrap items-center gap-2 font-medium">
                                    {i.title}
                                    <Badge
                                        variant={
                                            i.urgency === 3
                                                ? 'default'
                                                : 'outline'
                                        }
                                    >
                                        {when[i.urgency] ?? 'Later'}
                                    </Badge>
                                    {i.stakes_cents !== null && (
                                        <span className="text-sm text-muted-foreground">
                                            {dollars(i.stakes_cents)} at stake
                                        </span>
                                    )}
                                </p>
                                <p className="text-sm text-muted-foreground">
                                    {i.why}
                                </p>
                            </div>
                            <div className="flex flex-wrap gap-2 justify-self-start">
                                {i.reach?.call && (
                                    <Button asChild size="lg">
                                        <a href={i.reach.call}>
                                            <PhoneIcon aria-hidden="true" />{' '}
                                            Call
                                        </a>
                                    </Button>
                                )}
                                {i.reach?.message && (
                                    <Button asChild size="lg" variant="outline">
                                        <Link href={i.reach.message}>
                                            <MessageSquareIcon aria-hidden="true" />{' '}
                                            Message
                                        </Link>
                                    </Button>
                                )}
                                <Button
                                    asChild
                                    size="lg"
                                    variant={
                                        i.urgency === 3 && !i.reach?.call
                                            ? 'default'
                                            : 'outline'
                                    }
                                >
                                    <Link href={i.url}>{i.action}</Link>
                                </Button>
                            </div>
                        </li>
                    ))}
                </ol>
            )}
        </section>
    );
}
