import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';

type Props = {
    sla_hours: number;
    items: {
        ulid: string;
        label: string;
        deal: string;
        street: string;
        agent: string | null;
        uploaded_by?: string | null;
        submitted_at: string | null;
        overdue: boolean;
        mine: boolean;
        reviewer: string | null;
        risk: { score: number; level: string; reasons: string[] };
    }[];
    reasons: string[];
    contracts?: {
        packet: string;
        deal: string;
        street: string;
        title?: string;
        made?: string | null;
        agent: string | null;
        sent_at: string | null;
    }[];
};

/** Documents waiting for review, oldest first: assigned to the reviewer with the lightest load. */
export default function ReviewQueue({
    sla_hours,
    items,
    contracts = [],
}: Props) {
    const [onlyMine, setOnlyMine] = useState(true);
    const [picked, setPicked] = useState<string[]>([]);
    const [riskFirst, setRiskFirst] = useState(false);
    const filtered =
        onlyMine && items.some((i) => i.mine)
            ? items.filter((i) => i.mine)
            : items;
    const shown = riskFirst
        ? [...filtered].sort((a, b) => b.risk.score - a.risk.score)
        : filtered;
    const toggle = (ulid: string) =>
        setPicked(
            picked.includes(ulid)
                ? picked.filter((p) => p !== ulid)
                : [...picked, ulid],
        );

    return (
        <>
            <Head title="Review queue" />
            <div className="flex max-w-4xl flex-col gap-4 p-4 md:p-6">
                <PageHeader
                    title="Review queue"
                    description={`${items.length + contracts.length} waiting (${items.length} ${items.length === 1 ? 'document' : 'documents'}, ${contracts.length} ${contracts.length === 1 ? 'contract' : 'contracts'}). Documents are due within ${sla_hours} hours of upload.`}
                    actions={
                        <Button variant="outline" asChild>
                            <Link href="/deals/compliance">
                                Compliance checks and rules
                            </Link>
                        </Button>
                    }
                />
                {/* QA 18 Dec (Dinakar FB-27): contracts the agents sent for the broker to approve. */}
                {contracts.length > 0 && (
                    <section
                        aria-label="Contracts to approve"
                        className="grid gap-2 rounded-lg border border-amber-300 bg-amber-50 p-4 text-amber-950 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100"
                    >
                        <h2 className="font-semibold">
                            Contracts to approve ({contracts.length})
                        </h2>
                        <ul className="grid gap-1 text-sm">
                            {contracts.map((c) => (
                                <li
                                    key={c.packet}
                                    className="flex flex-wrap items-center justify-between gap-2"
                                >
                                    <span>
                                        {c.title || c.street}
                                        {c.agent ? `, from ${c.agent}` : ''}
                                        {c.made && (
                                            <span className="block text-xs opacity-80">
                                                Made {c.made}
                                            </span>
                                        )}
                                    </span>
                                    <Button size="sm" asChild>
                                        <Link
                                            href={`/forms/packets/${c.packet}`}
                                        >
                                            Check and approve
                                        </Link>
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
                <div className="flex flex-wrap items-center gap-2 text-sm">
                    <div
                        role="group"
                        aria-label="Whose reviews"
                        className="flex rounded border"
                    >
                        <button
                            type="button"
                            aria-pressed={onlyMine}
                            className={`px-3 py-1.5 ${onlyMine ? 'bg-muted font-medium' : ''}`}
                            onClick={() => setOnlyMine(true)}
                        >
                            Mine
                        </button>
                        <button
                            type="button"
                            aria-pressed={!onlyMine}
                            className={`px-3 py-1.5 ${!onlyMine ? 'bg-muted font-medium' : ''}`}
                            onClick={() => setOnlyMine(false)}
                        >
                            Everyone
                        </button>
                    </div>
                    <label className="flex items-center gap-2">
                        <input
                            type="checkbox"
                            checked={riskFirst}
                            onChange={(e) => setRiskFirst(e.target.checked)}
                        />
                        Riskiest deals first
                    </label>
                    <Button
                        size="sm"
                        disabled={picked.length === 0}
                        onClick={() =>
                            router.post(
                                '/deals/review/bulk',
                                { items: picked },
                                {
                                    preserveScroll: true,
                                    onSuccess: () => setPicked([]),
                                },
                            )
                        }
                    >
                        Approve {picked.length || ''} selected
                    </Button>
                </div>
                <ul className="divide-y rounded-lg border text-sm">
                    {shown.length === 0 && (
                        <li className="p-3 text-muted-foreground">
                            Nothing waiting. Nice.
                        </li>
                    )}
                    {shown.map((i) => (
                        <li
                            key={i.ulid}
                            className="flex flex-wrap items-center justify-between gap-2 p-3"
                        >
                            <label className="flex items-start gap-2">
                                <input
                                    type="checkbox"
                                    className="mt-1 size-4"
                                    checked={picked.includes(i.ulid)}
                                    onChange={() => toggle(i.ulid)}
                                    aria-label={`Select ${i.label}`}
                                />
                                <span className="grid">
                                    <Link
                                        className="font-medium hover:underline"
                                        href={`/deals/${i.deal}`}
                                    >
                                        {i.label}
                                    </Link>
                                    <span className="text-muted-foreground">
                                        {i.street} · {i.agent}&apos;s deal ·{' '}
                                        {i.uploaded_by
                                            ? `uploaded by ${i.uploaded_by} · `
                                            : ''}
                                        {i.submitted_at
                                            ? new Date(
                                                  i.submitted_at,
                                              ).toLocaleString()
                                            : ''}
                                        {i.reviewer
                                            ? ` · to review: ${i.reviewer}`
                                            : ''}
                                    </span>
                                </span>
                            </label>
                            <span className="flex items-center gap-2">
                                {i.risk.level !== 'low' && (
                                    <Badge
                                        variant={
                                            i.risk.level === 'high'
                                                ? 'destructive'
                                                : 'outline'
                                        }
                                        title={i.risk.reasons.join(', ')}
                                    >
                                        Risk {i.risk.score}
                                    </Badge>
                                )}
                                {i.overdue && (
                                    <Badge variant="destructive">Overdue</Badge>
                                )}
                                <Button
                                    size="sm"
                                    onClick={() =>
                                        router.post(
                                            `/deals/items/${i.ulid}/review`,
                                            { action: 'approve' },
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    Approve
                                </Button>
                                <FixButton ulid={i.ulid} />
                                <Button size="sm" variant="outline" asChild>
                                    <Link href={`/deals/${i.deal}`}>Open</Link>
                                </Button>
                            </span>
                        </li>
                    ))}
                </ul>
            </div>
        </>
    );
}

ReviewQueue.layout = {
    breadcrumbs: [{ title: 'Review queue', href: '/deals/review' }],
};

/** QA 16 Dec (Lakshmi F11): ask for a fix straight from the queue, with what to fix (the agent is told at once). */
function FixButton({ ulid }: { ulid: string }) {
    const [open, setOpen] = useState(false);
    const [reason, setReason] = useState('');
    if (!open) {
        return (
            <Button size="sm" variant="outline" onClick={() => setOpen(true)}>
                Needs a fix
            </Button>
        );
    }

    return (
        <span className="flex w-full flex-wrap items-center gap-2">
            <Input
                aria-label="What to fix"
                placeholder="What to fix, for example: buyer initials missing on page 4"
                className="min-w-0 flex-1"
                value={reason}
                onChange={(e) => setReason(e.target.value)}
            />
            <Button
                size="sm"
                disabled={reason.trim().length < 5}
                onClick={() =>
                    router.post(
                        `/deals/items/${ulid}/review`,
                        { action: 'fix', reason },
                        { preserveScroll: true },
                    )
                }
            >
                Send to the agent
            </Button>
            <Button size="sm" variant="ghost" onClick={() => setOpen(false)}>
                Cancel
            </Button>
        </span>
    );
}
