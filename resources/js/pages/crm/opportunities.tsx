import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { EmptyState } from '@/components/ui/empty-state';
import { FilterBar } from '@/components/ui/filter-bar';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { Pagination } from '@/components/ui/pagination';
import { cn } from '@/lib/utils';

type Card = {
    ulid: string;
    title: string | null;
    contact: string | null;
    name: string;
    email: string | null;
    phone: string | null;
    pipeline: string | null;
    stage: string | null;
    value_cents: number | null;
    expected_close: string | null;
    agent: string | null;
    source: string | null;
    status: 'open' | 'won' | 'lost';
    last_activity: string | null;
    days_in_stage: number | null;
    deal: boolean;
};
type Column = {
    ulid: string;
    name: string;
    outcome: 'won' | 'lost' | null;
    probability: number | null;
    under_contract: boolean;
    count: number;
    value_cents: number;
    forecast_cents: number | null;
    cards: Card[];
};
type Filters = {
    view: string;
    pipeline: string;
    stage: string;
    agent: string;
    source: string;
    status: string;
    from: string;
    to: string;
    q: string;
    sort: string;
};
type PipelineOption = {
    ulid: string;
    name: string;
    private: boolean;
    stages: { ulid: string; name: string }[];
};
type Person = { id: number; name: string };
type Props = {
    view: 'board' | 'list';
    filters: Filters;
    pipelines: PipelineOption[];
    pipeline: { ulid: string; name: string } | null;
    board: Column[] | null;
    rows: { data: Card[]; total: number; page: number; pages: number } | null;
    totals: { count: number; value_cents: number; forecast_cents: number };
    agents: Person[];
    sources: string[];
    views: {
        ulid: string;
        name: string;
        filters: Partial<Filters>;
        mine: boolean;
    }[];
    canAssign: boolean;
    assignable: Person[];
};

const keep = { preserveScroll: true, preserveState: true };
const dollars = (cents: number | null | undefined): string =>
    cents === null || cents === undefined
        ? '—'
        : new Intl.NumberFormat('en-US', {
              style: 'currency',
              currency: 'USD',
              maximumFractionDigits: 0,
          }).format(cents / 100);
const select = 'h-9 rounded-md border bg-background px-2 text-sm';
const defaults: Filters = {
    view: 'board',
    pipeline: '',
    stage: '',
    agent: '',
    source: '',
    status: 'open',
    from: '',
    to: '',
    q: '',
    sort: 'recent',
};

/**
 * OP2: CRM › Opportunities. Every buyer and seller you are working with, as a board (one pipeline, stage by stage) or a
 * list (all pipelines), with filters, saved views and changes to many cards at once.
 */
/** QA 28 Dec (BUG-083): where a card came from, in plain words. */
const OPPORTUNITY_SOURCES: Record<string, string> = {
    website: 'Website',
    moved: 'Moved on the board',
    zillow: 'Zillow',
    realtor_com: 'Realtor.com',
    homes_com: 'Homes.com',
    facebook: 'Facebook',
    google: 'Google',
    referral: 'Referral',
    open_house: 'Open house',
    sign: 'Yard sign',
    sphere: 'Sphere',
    import: 'Imported',
    manual: 'Added by hand',
    lead: 'New lead',
    other: 'Other',
};

export default function Opportunities(props: Props) {
    const { view, filters, pipelines, pipeline, totals, views } = props;
    const [q, setQ] = useState(filters.q);
    const go = (next: Partial<Filters>) => {
        const merged = { ...filters, ...next };
        const query = Object.fromEntries(
            Object.entries(merged).filter(
                ([k, v]) => v !== '' && v !== defaults[k as keyof Filters],
            ),
        );
        router.get('/opportunities', query, { preserveScroll: true });
    };
    const stagesFor =
        pipelines.find((p) => p.ulid === (pipeline?.ulid ?? filters.pipeline))
            ?.stages ?? [];
    const active =
        filters.stage !== '' ||
        filters.agent !== '' ||
        filters.source !== '' ||
        filters.status !== 'open' ||
        filters.from !== '' ||
        filters.to !== '' ||
        filters.q !== '';

    return (
        <>
            <Head title="Pipeline" />
            <div className="flex flex-col gap-4 p-4 md:p-6">
                <PageHeader
                    title="Pipeline"
                    description="Everyone you are working with, stage by stage. New leads land in the first stage by themselves."
                    actions={
                        <span className="flex flex-wrap gap-2">
                            <span
                                role="group"
                                aria-label="Show as"
                                className="inline-flex rounded-md border p-0.5"
                            >
                                {(['board', 'list'] as const).map((v) => (
                                    <Button
                                        key={v}
                                        size="sm"
                                        variant={
                                            view === v ? 'secondary' : 'ghost'
                                        }
                                        aria-pressed={view === v}
                                        onClick={() => go({ view: v })}
                                    >
                                        {v === 'board' ? 'Board' : 'List'}
                                    </Button>
                                ))}
                            </span>
                            <Button variant="outline" asChild>
                                <Link href="/pipelines">Manage pipelines</Link>
                            </Button>
                        </span>
                    }
                />

                <FilterBar
                    active={active}
                    onClear={() =>
                        go({
                            stage: '',
                            agent: '',
                            source: '',
                            status: 'open',
                            from: '',
                            to: '',
                            q: '',
                        })
                    }
                >
                    <form
                        className="flex gap-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            go({ q });
                        }}
                    >
                        <Input
                            aria-label="Search by name, email or phone"
                            placeholder="Search name, email or phone"
                            className="w-60"
                            value={q}
                            onChange={(e) => setQ(e.target.value)}
                        />
                        <Button type="submit" variant="outline">
                            Search
                        </Button>
                    </form>
                    <select
                        aria-label="Pipeline"
                        className={select}
                        value={pipeline?.ulid ?? filters.pipeline}
                        onChange={(e) =>
                            go({ pipeline: e.target.value, stage: '' })
                        }
                    >
                        {view === 'list' && (
                            <option value="">All pipelines</option>
                        )}
                        {pipelines.map((p) => (
                            <option key={p.ulid} value={p.ulid}>
                                {p.name}
                                {p.private ? ' (only you)' : ''}
                            </option>
                        ))}
                    </select>
                    {view === 'list' && stagesFor.length > 0 && (
                        <select
                            aria-label="Stage"
                            className={select}
                            value={filters.stage}
                            onChange={(e) => go({ stage: e.target.value })}
                        >
                            <option value="">Every stage</option>
                            {stagesFor.map((s) => (
                                <option key={s.ulid} value={s.ulid}>
                                    {s.name}
                                </option>
                            ))}
                        </select>
                    )}
                    <select
                        aria-label="Agent"
                        className={select}
                        value={filters.agent}
                        onChange={(e) => go({ agent: e.target.value })}
                    >
                        <option value="">Every agent</option>
                        <option value="me">Mine</option>
                        {props.canAssign && (
                            <option value="none">No agent yet</option>
                        )}
                        {props.canAssign &&
                            props.agents.map((a) => (
                                <option key={a.id} value={String(a.id)}>
                                    {a.name}
                                </option>
                            ))}
                    </select>
                    {props.sources.length > 0 && (
                        <select
                            aria-label="Source"
                            className={select}
                            value={filters.source}
                            onChange={(e) => go({ source: e.target.value })}
                        >
                            <option value="">Every source</option>
                            {props.sources.map((s) => (
                                <option key={s} value={s}>
                                    {OPPORTUNITY_SOURCES[s] ??
                                        s.charAt(0).toUpperCase() +
                                            s.slice(1).replaceAll('_', ' ')}
                                </option>
                            ))}
                        </select>
                    )}
                    {view === 'list' && (
                        <select
                            aria-label="Status"
                            className={select}
                            value={filters.status}
                            onChange={(e) => go({ status: e.target.value })}
                        >
                            <option value="open">Open</option>
                            <option value="won">Won</option>
                            <option value="lost">Lost</option>
                            <option value="all">All</option>
                        </select>
                    )}
                    <label className="flex items-center gap-1 text-sm">
                        Added from
                        <Input
                            type="date"
                            className="w-40"
                            value={filters.from}
                            onChange={(e) => go({ from: e.target.value })}
                        />
                    </label>
                    <label className="flex items-center gap-1 text-sm">
                        to
                        <Input
                            type="date"
                            className="w-40"
                            value={filters.to}
                            onChange={(e) => go({ to: e.target.value })}
                        />
                    </label>
                </FilterBar>

                <SavedViews
                    views={views}
                    filters={filters}
                    canShare={props.canAssign}
                    open={(f) => go({ ...defaults, ...f })}
                />

                <p className="text-sm text-muted-foreground">
                    {totals.count} {totals.count === 1 ? 'card' : 'cards'} ·{' '}
                    {dollars(totals.value_cents)} in total · Forecast{' '}
                    <strong className="text-foreground">
                        {dollars(totals.forecast_cents)}
                    </strong>{' '}
                    (an estimate: each open card's value times how likely its
                    stage is to close)
                </p>

                {view === 'board' && props.board !== null ? (
                    <BoardView columns={props.board} />
                ) : props.rows !== null ? (
                    <ListView
                        rows={props.rows}
                        stages={stagesFor}
                        pipelines={pipelines}
                        canAssign={props.canAssign}
                        assignable={props.assignable}
                        sort={filters.sort}
                        onSort={(sort) => go({ sort })}
                        onPage={(page) =>
                            router.get(
                                '/opportunities',
                                { ...filters, page },
                                { preserveScroll: true },
                            )
                        }
                    />
                ) : (
                    <EmptyState
                        title="No pipelines yet"
                        description="Set up a pipeline to start tracking your buyers and sellers."
                        action={
                            <Button asChild>
                                <Link href="/pipelines">Set up pipelines</Link>
                            </Button>
                        }
                    />
                )}
            </div>
        </>
    );
}

function SavedViews({
    views,
    filters,
    canShare,
    open,
}: {
    views: Props['views'];
    filters: Filters;
    canShare: boolean;
    open: (f: Partial<Filters>) => void;
}) {
    const [name, setName] = useState('');
    const [shared, setShared] = useState(false);
    const [saving, setSaving] = useState(false);

    return (
        <div className="flex flex-wrap items-center gap-2 text-sm">
            <span className="text-muted-foreground">Saved views:</span>
            {views.length === 0 && (
                <span className="text-muted-foreground">none yet</span>
            )}
            {views.map((v) => (
                <span
                    key={v.ulid}
                    className="inline-flex items-center rounded-md border"
                >
                    <button
                        type="button"
                        className="px-2 py-1 hover:bg-accent"
                        onClick={() => open(v.filters)}
                    >
                        {v.name}
                    </button>
                    {v.mine && (
                        <button
                            type="button"
                            aria-label={`Remove the view ${v.name}`}
                            className="border-l px-2 py-1 text-muted-foreground hover:bg-accent"
                            onClick={() =>
                                router.delete(
                                    `/opportunities/views/${v.ulid}`,
                                    keep,
                                )
                            }
                        >
                            ×
                        </button>
                    )}
                </span>
            ))}
            {saving ? (
                <form
                    className="flex flex-wrap items-center gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        router.post(
                            '/opportunities/views',
                            { name, filters, shared },
                            {
                                ...keep,
                                onSuccess: () => {
                                    setSaving(false);
                                    setName('');
                                },
                            },
                        );
                    }}
                >
                    <Input
                        aria-label="Name for this view"
                        placeholder="e.g. Hot buyers this month"
                        className="h-8 w-56"
                        maxLength={80}
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                    />
                    {canShare && (
                        <label className="flex items-center gap-1">
                            <input
                                type="checkbox"
                                checked={shared}
                                onChange={(e) => setShared(e.target.checked)}
                            />
                            Share with the team
                        </label>
                    )}
                    <Button
                        type="submit"
                        size="sm"
                        disabled={name.trim() === ''}
                    >
                        Save view
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        onClick={() => setSaving(false)}
                    >
                        Cancel
                    </Button>
                </form>
            ) : (
                <Button
                    size="sm"
                    variant="ghost"
                    onClick={() => setSaving(true)}
                >
                    Save these filters as a view
                </Button>
            )}
        </div>
    );
}

function BoardView({ columns }: { columns: Column[] }) {
    const [dragging, setDragging] = useState<string | null>(null);
    const [over, setOver] = useState<string | null>(null);
    const [starting, setStarting] = useState<Card | null>(null);
    const find = (ulid: string) =>
        columns.flatMap((c) => c.cards).find((c) => c.ulid === ulid) ?? null;
    // OP3: moving a card into "Under contract" asks how to start the transaction (unless it already has one).
    const move = (card: string, stage: string) =>
        router.post(
            `/opportunities/${card}/stage`,
            { stage },
            {
                ...keep,
                onSuccess: () => {
                    const c = find(card);
                    if (
                        c !== null &&
                        !c.deal &&
                        columns.find((s) => s.ulid === stage)?.under_contract
                    ) {
                        setStarting(c);
                    }
                },
            },
        );

    return (
        <div className="flex gap-3 overflow-x-auto pb-4">
            {columns.map((stage) => (
                // oxlint-disable-next-line jsx-a11y/no-noninteractive-element-interactions -- drag and drop is extra; each card has a "Move to" list for keyboards
                <section
                    key={stage.ulid}
                    aria-label={`${stage.name}, ${stage.count} cards`}
                    onDragOver={(e) => {
                        e.preventDefault();
                        setOver(stage.ulid);
                    }}
                    onDragLeave={() => setOver(null)}
                    onDrop={(e) => {
                        e.preventDefault();
                        setOver(null);
                        if (dragging) {
                            move(dragging, stage.ulid);
                        }
                        setDragging(null);
                    }}
                    className={cn(
                        'flex w-64 shrink-0 flex-col gap-2 rounded-lg border bg-muted/30 p-2',
                        over === stage.ulid && 'border-primary bg-accent',
                    )}
                >
                    <header className="grid gap-0.5 px-1">
                        <h2 className="flex items-center justify-between text-sm font-semibold">
                            {stage.name}
                            <Badge
                                variant={
                                    stage.outcome === 'won'
                                        ? 'default'
                                        : 'secondary'
                                }
                            >
                                {stage.count}
                            </Badge>
                        </h2>
                        <span className="text-xs text-muted-foreground">
                            {dollars(stage.value_cents)}
                            {stage.forecast_cents !== null &&
                            stage.probability !== null
                                ? ` · ${stage.probability}% likely`
                                : ''}
                            {stage.under_contract ? ' · Under contract' : ''}
                        </span>
                    </header>
                    {stage.cards.map((card) => (
                        // oxlint-disable-next-line jsx-a11y/no-noninteractive-element-interactions -- drag and drop is extra; the "Move to" list works by keyboard
                        <article
                            key={card.ulid}
                            draggable
                            onDragStart={() => setDragging(card.ulid)}
                            className="grid gap-1 rounded-md border bg-background p-2 text-sm shadow-xs"
                        >
                            {card.contact ? (
                                <Link
                                    href={`/contacts/${card.contact}`}
                                    className="font-medium hover:underline"
                                >
                                    {card.name}
                                </Link>
                            ) : (
                                <span className="font-medium">{card.name}</span>
                            )}
                            {card.title && (
                                <span className="text-xs">{card.title}</span>
                            )}
                            <span className="text-xs text-muted-foreground">
                                {card.value_cents !== null
                                    ? `${dollars(card.value_cents)} · `
                                    : ''}
                                {card.days_in_stage !== null
                                    ? `${card.days_in_stage} days in stage`
                                    : 'New'}
                                {card.agent ? ` · ${card.agent}` : ''}
                            </span>
                            {card.deal ? (
                                <a
                                    href={`/opportunities/${card.ulid}/transaction`}
                                    className="w-fit text-xs font-medium underline"
                                >
                                    Open the transaction
                                </a>
                            ) : (
                                stage.under_contract && (
                                    <Button
                                        size="sm"
                                        className="h-7 w-fit text-xs"
                                        onClick={() => setStarting(card)}
                                    >
                                        Start the transaction
                                    </Button>
                                )
                            )}
                            <label
                                className="sr-only"
                                htmlFor={`move-${card.ulid}`}
                            >
                                Move {card.name} to
                            </label>
                            <select
                                id={`move-${card.ulid}`}
                                className="rounded border bg-background px-1 py-0.5 text-xs"
                                value={stage.ulid}
                                onChange={(e) =>
                                    move(card.ulid, e.target.value)
                                }
                            >
                                {columns.map((s) => (
                                    <option key={s.ulid} value={s.ulid}>
                                        {s.name}
                                    </option>
                                ))}
                            </select>
                        </article>
                    ))}
                    {stage.count > stage.cards.length && (
                        <p className="px-1 text-xs text-muted-foreground">
                            +{stage.count - stage.cards.length} more (use the
                            list to see them all)
                        </p>
                    )}
                </section>
            ))}
            <StartTransaction
                card={starting}
                onClose={() => setStarting(null)}
            />
        </div>
    );
}

/**
 * OP3: the card is under contract; start its transaction from the signed contract (Deal-IQ reads it) or by typing it
 * in. A contract everyone signed in RightAlly e-sign starts the transaction by itself.
 */
function StartTransaction({
    card,
    onClose,
}: {
    card: Card | null;
    onClose: () => void;
}) {
    const query = card
        ? `?${new URLSearchParams({ opportunity: card.ulid, ...(card.contact ? { contact: card.contact } : {}) }).toString()}#start`
        : '';

    return (
        <Dialog open={card !== null} onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        Start the transaction for {card?.name}
                    </DialogTitle>
                    <DialogDescription>
                        Signed in RightAlly e-sign? Then it starts by itself
                        when the last person signs. Otherwise, choose one:
                    </DialogDescription>
                </DialogHeader>
                <div className="grid gap-2 text-sm">
                    <Button asChild>
                        <Link href={`/deals${query}`}>
                            Upload the signed contract
                        </Link>
                    </Button>
                    <p className="text-muted-foreground">
                        Deal-IQ reads it and fills in the people, price and
                        dates for you to check. On the same page you can also
                        describe it, or type it in yourself.
                    </p>
                </div>
                <DialogFooter>
                    <Button variant="ghost" onClick={onClose}>
                        Not now
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function ListView({
    rows,
    stages,
    pipelines,
    canAssign,
    assignable,
    sort,
    onSort,
    onPage,
}: {
    rows: NonNullable<Props['rows']>;
    stages: { ulid: string; name: string }[];
    pipelines: PipelineOption[];
    canAssign: boolean;
    assignable: Person[];
    sort: string;
    onSort: (sort: string) => void;
    onPage: (page: number) => void;
}) {
    const [picked, setPicked] = useState<string[]>([]);
    const [stage, setStage] = useState('');
    const [owner, setOwner] = useState('');
    const [tag, setTag] = useState('');
    const all = rows.data.map((r) => r.ulid);
    const toggle = (u: string) =>
        setPicked((p) =>
            p.includes(u) ? p.filter((x) => x !== u) : [...p, u],
        );
    const bulk = (data: Record<string, string>) =>
        router.post(
            '/opportunities/bulk',
            { cards: picked, ...data },
            { ...keep, onSuccess: () => setPicked([]) },
        );
    const moveStages =
        stages.length > 0
            ? [{ name: '', stages }]
            : pipelines.map((p) => ({ name: p.name, stages: p.stages }));

    if (rows.data.length === 0) {
        return (
            <EmptyState
                title="No cards match"
                description="Try clearing a filter, or choose another pipeline."
            />
        );
    }

    return (
        <div className="grid gap-3">
            {picked.length > 0 && (
                <div className="flex flex-wrap items-center gap-2 rounded-md border bg-muted/40 p-2 text-sm">
                    <span className="font-medium">{picked.length} chosen</span>
                    <select
                        aria-label="Move the chosen cards to"
                        className={select}
                        value={stage}
                        onChange={(e) => setStage(e.target.value)}
                    >
                        <option value="">Move to…</option>
                        {moveStages.map((g) =>
                            g.name === '' ? (
                                g.stages.map((s) => (
                                    <option key={s.ulid} value={s.ulid}>
                                        {s.name}
                                    </option>
                                ))
                            ) : (
                                <optgroup key={g.name} label={g.name}>
                                    {g.stages.map((s) => (
                                        <option key={s.ulid} value={s.ulid}>
                                            {s.name}
                                        </option>
                                    ))}
                                </optgroup>
                            ),
                        )}
                    </select>
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={stage === ''}
                        onClick={() => bulk({ action: 'move', stage })}
                    >
                        Move
                    </Button>
                    {canAssign && (
                        <>
                            <select
                                aria-label="Give the chosen cards to"
                                className={select}
                                value={owner}
                                onChange={(e) => setOwner(e.target.value)}
                            >
                                <option value="">Give to…</option>
                                {assignable.map((a) => (
                                    <option key={a.id} value={String(a.id)}>
                                        {a.name}
                                    </option>
                                ))}
                            </select>
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={owner === ''}
                                onClick={() =>
                                    bulk({ action: 'assign', owner })
                                }
                            >
                                Assign
                            </Button>
                        </>
                    )}
                    <Input
                        aria-label="Tag for the chosen people"
                        placeholder="Tag, e.g. hot"
                        className="h-9 w-36"
                        maxLength={40}
                        value={tag}
                        onChange={(e) => setTag(e.target.value)}
                    />
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={tag.trim() === ''}
                        onClick={() => bulk({ action: 'tag', tag })}
                    >
                        Tag
                    </Button>
                    <Button
                        size="sm"
                        variant="ghost"
                        onClick={() => setPicked([])}
                    >
                        Clear
                    </Button>
                </div>
            )}
            <div className="flex items-center gap-2 text-sm">
                <label htmlFor="opp-sort">Sort by</label>
                <select
                    id="opp-sort"
                    className={select}
                    value={sort}
                    onChange={(e) => onSort(e.target.value)}
                >
                    <option value="recent">Last stage change</option>
                    <option value="added">Newest added</option>
                    <option value="value">Biggest value</option>
                    <option value="close">Expected close</option>
                </select>
            </div>
            <div className="overflow-x-auto rounded-md border">
                <table className="w-full text-sm">
                    <thead className="bg-muted/50 text-left">
                        <tr>
                            <th className="p-2">
                                <input
                                    type="checkbox"
                                    aria-label="Choose every card on this page"
                                    checked={
                                        picked.length > 0 &&
                                        all.every((u) => picked.includes(u))
                                    }
                                    onChange={(e) =>
                                        setPicked(e.target.checked ? all : [])
                                    }
                                />
                            </th>
                            <th className="p-2">Name</th>
                            <th className="p-2">Email</th>
                            <th className="p-2">Phone</th>
                            <th className="p-2">Pipeline</th>
                            <th className="p-2">Stage</th>
                            <th className="p-2 text-right">Value</th>
                            <th className="p-2">Agent</th>
                            <th className="p-2">Source</th>
                            <th className="p-2">Last activity</th>
                            <th className="p-2 text-right">Days in stage</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.data.map((r) => (
                            <tr key={r.ulid} className="border-t">
                                <td className="p-2">
                                    <input
                                        type="checkbox"
                                        aria-label={`Choose ${r.name}`}
                                        checked={picked.includes(r.ulid)}
                                        onChange={() => toggle(r.ulid)}
                                    />
                                </td>
                                <td className="p-2">
                                    {r.contact ? (
                                        <Link
                                            href={`/contacts/${r.contact}`}
                                            className="font-medium hover:underline"
                                        >
                                            {r.name}
                                        </Link>
                                    ) : (
                                        r.name
                                    )}
                                    {r.title && (
                                        <span className="block text-xs text-muted-foreground">
                                            {r.title}
                                        </span>
                                    )}
                                </td>
                                <td className="p-2">{r.email ?? '—'}</td>
                                <td className="p-2">{r.phone ?? '—'}</td>
                                <td className="p-2">{r.pipeline}</td>
                                <td className="p-2">
                                    {r.stage}
                                    {r.status !== 'open' && (
                                        <Badge
                                            variant="outline"
                                            className="ml-1"
                                        >
                                            {r.status === 'won'
                                                ? 'Won'
                                                : 'Lost'}
                                        </Badge>
                                    )}
                                </td>
                                <td className="p-2 text-right">
                                    {dollars(r.value_cents)}
                                </td>
                                <td className="p-2">{r.agent ?? '—'}</td>
                                <td className="p-2">{r.source ?? '—'}</td>
                                <td className="p-2">
                                    {r.last_activity ?? '—'}
                                </td>
                                <td className="p-2 text-right">
                                    {r.days_in_stage ?? '—'}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            <Pagination
                page={rows.page}
                lastPage={rows.pages}
                total={rows.total}
                onPageChange={onPage}
            />
        </div>
    );
}

Opportunities.layout = {
    breadcrumbs: [{ title: 'Pipeline', href: '/opportunities' }],
};
