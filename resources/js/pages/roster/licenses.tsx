import { Head, Link } from '@inertiajs/react';
import { useMemo, useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';

type Row = {
    who: string;
    ulid: string | null;
    role: string;
    state: string | null;
    number: string | null;
    expires_on: string | null;
    days: number | null;
    level: string;
    on_rightally: boolean;
    source: string;
};

const show: { key: string; label: string; test: (r: Row) => boolean }[] = [
    { key: 'all', label: 'Everyone', test: () => true },
    {
        key: 'soon',
        label: 'Expired or within 90 days',
        test: (r) =>
            ['expired', 'within_30', 'within_60', 'within_90'].includes(
                r.level,
            ),
    },
    { key: 'expired', label: 'Expired', test: (r) => r.level === 'expired' },
    {
        key: 'missing',
        label: 'No date on file',
        test: (r) => r.level === 'missing' || r.level === 'unknown',
    },
    {
        key: 'notjoined',
        label: 'Not on RightAlly yet',
        test: (r) => !r.on_rightally,
    },
];

const dateText = (iso: string) =>
    new Date(`${iso}T12:00:00`).toLocaleDateString('en-US', {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
    });

function When({ r }: { r: Row }) {
    if (r.level === 'missing') {
        return <Badge variant="destructive">No license on file</Badge>;
    }
    if (r.days === null) {
        return <span className="text-muted-foreground">Not known</span>;
    }
    if (r.days < 0) {
        return (
            <Badge variant="destructive">
                Expired {Math.abs(r.days)} days ago
            </Badge>
        );
    }
    const text = r.days === 0 ? 'Expires today' : `${r.days} days left`;
    if (r.days <= 30) {
        return <Badge variant="destructive">{text}</Badge>;
    }
    if (r.days <= 90) {
        return <Badge variant="outline">{text}</Badge>;
    }

    return <span className="text-muted-foreground">{text}</span>;
}

/**
 * Broker's request (Dec 2026): every license at the brokerage with its expiry date, the soonest at the top — the
 * brokerage's own, each agent's on RightAlly, and agents the state lists under the brokerage who haven't joined.
 */
export default function Licenses({ rows }: { rows: Row[] }) {
    const [filter, setFilter] = useState('all');
    const [q, setQ] = useState('');
    const list = useMemo(() => {
        const test = show.find((s) => s.key === filter)?.test ?? (() => true);
        const words = q.trim().toLowerCase();

        return rows.filter(
            (r) =>
                test(r) &&
                (words === '' ||
                    `${r.who} ${r.number ?? ''} ${r.state ?? ''}`
                        .toLowerCase()
                        .includes(words)),
        );
    }, [rows, filter, q]);
    const count = (key: string) =>
        rows.filter(show.find((s) => s.key === key)!.test).length;

    return (
        <>
            <Head title="License expiry dates" />
            <div className="flex max-w-5xl flex-col gap-4 p-4 md:p-6">
                <PageHeader
                    title="License expiry dates"
                    description="Every license at your brokerage, the soonest to expire at the top. Agents are reminded 60, 30 and 7 days before theirs expire."
                    actions={
                        <a
                            className="text-sm underline"
                            href="/roster/licenses.csv"
                        >
                            Download (CSV)
                        </a>
                    }
                />

                <div
                    className="flex flex-wrap gap-2"
                    role="group"
                    aria-label="Show"
                >
                    {show.map((s) => (
                        <button
                            key={s.key}
                            type="button"
                            aria-pressed={filter === s.key}
                            onClick={() => setFilter(s.key)}
                            className={`rounded-full border px-3 py-1.5 text-sm ${filter === s.key ? 'border-primary bg-primary text-primary-foreground' : 'hover:bg-muted'}`}
                        >
                            {s.label} ({count(s.key)})
                        </button>
                    ))}
                </div>
                <Input
                    type="search"
                    aria-label="Search by name or license number"
                    placeholder="Search by name or license number"
                    className="max-w-sm"
                    value={q}
                    onChange={(e) => setQ(e.target.value)}
                />

                {list.length === 0 ? (
                    <p className="rounded-lg border border-dashed p-6 text-center text-muted-foreground">
                        Nobody matches. Try "Everyone".
                    </p>
                ) : (
                    <div className="overflow-x-auto rounded-lg border">
                        <table className="w-full text-sm">
                            <thead className="bg-muted/50 text-left">
                                <tr>
                                    <th className="p-3 font-medium">Name</th>
                                    <th className="p-3 font-medium">License</th>
                                    <th className="p-3 font-medium">Expires</th>
                                    <th className="p-3 font-medium">
                                        Time left
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {list.map((r, i) => (
                                    <tr
                                        key={`${r.ulid ?? r.who}-${r.number ?? i}`}
                                        className="border-t align-top"
                                    >
                                        <td className="p-3">
                                            {r.ulid ? (
                                                <Link
                                                    href={`/roster/${r.ulid}`}
                                                    className="font-medium underline-offset-2 hover:underline"
                                                >
                                                    {r.who}
                                                </Link>
                                            ) : (
                                                <span className="font-medium">
                                                    {r.who}
                                                </span>
                                            )}
                                            <div className="text-xs text-muted-foreground">
                                                {r.role === 'Brokerage'
                                                    ? 'Brokerage license'
                                                    : r.role === 'Owner'
                                                      ? "Owner's broker license"
                                                      : r.on_rightally
                                                        ? 'On RightAlly'
                                                        : 'Not on RightAlly yet (from state records)'}
                                            </div>
                                        </td>
                                        <td className="p-3">
                                            {r.number
                                                ? `${r.state ?? ''} ${r.number}`.trim()
                                                : '—'}
                                        </td>
                                        <td className="p-3">
                                            {r.expires_on
                                                ? dateText(r.expires_on)
                                                : '—'}
                                            {r.source === 'state' &&
                                                r.on_rightally && (
                                                    <div className="text-xs text-muted-foreground">
                                                        From state records
                                                    </div>
                                                )}
                                        </td>
                                        <td className="p-3">
                                            <When r={r} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </>
    );
}
