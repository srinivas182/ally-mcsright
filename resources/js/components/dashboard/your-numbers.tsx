import { router } from '@inertiajs/react';
import { ArrowDown, ArrowUp, Check, Pencil, Plus, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';

import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { getJson } from '@/lib/http';

export type NumberTile = {
    id: number | null;
    measure: string;
    period: string;
    whose: string;
    show: 'number' | 'progress' | 'trend';
    goal: number | null;
    seen_by: 'me' | 'managers' | 'everyone';
    mine: boolean;
    title: string;
    value: number;
    empty?: boolean;
    unit: 'count' | 'money' | 'minutes';
    lower_is_better: boolean;
    trend: number[];
    foot: string;
};

export type NumberChoices = {
    measures: { key: string; label: string }[];
    periods: Record<string, string>;
    agents: { ulid: string; name: string }[];
    canShare: boolean;
};

const shown = (v: number, unit: NumberTile['unit']) =>
    unit === 'money'
        ? v >= 1_000_000
            ? `$${(v / 1_000_000).toFixed(1)}M`
            : `$${Math.round(v).toLocaleString('en-US')}`
        : unit === 'minutes'
          ? `${Number(v.toFixed(1))} min`
          : Math.round(v).toLocaleString('en-US');

function Trend({ values }: { values: number[] }) {
    const w = 180;
    const h = 40;
    const max = Math.max(...values, 1);
    const min = Math.min(...values, 0);
    const pts = values.map(
        (v, i) =>
            [
                (i / Math.max(1, values.length - 1)) * w,
                h - 4 - ((v - min) / Math.max(1, max - min)) * (h - 8),
            ] as const,
    );
    const line = pts
        .map(([x, y], i) => `${i ? 'L' : 'M'}${x.toFixed(1)} ${y.toFixed(1)}`)
        .join(' ');

    return (
        <svg
            viewBox={`0 0 ${w} ${h}`}
            className="mt-2 h-10 w-full"
            preserveAspectRatio="none"
            aria-hidden="true"
        >
            <path
                d={`${line} L${w} ${h} L0 ${h}Z`}
                className="fill-primary/10"
            />
            <path
                d={line}
                className="fill-none stroke-primary"
                strokeWidth={2}
                strokeLinejoin="round"
                vectorEffect="non-scaling-stroke"
            />
        </svg>
    );
}

function Progress({ tile }: { tile: NumberTile }) {
    if (tile.goal === null) {
        return null;
    }
    const pct = tile.lower_is_better
        ? Math.min(100, (tile.goal / Math.max(tile.value, 0.01)) * 100)
        : Math.min(100, (tile.value / tile.goal) * 100);
    const good = tile.lower_is_better
        ? tile.value <= tile.goal
        : tile.value >= tile.goal;

    return (
        <div className="mt-3 h-2 rounded-full bg-muted" aria-hidden="true">
            <div
                className={`h-2 rounded-full ${good ? 'bg-emerald-600' : 'bg-primary'}`}
                style={{ width: `${pct}%` }}
            />
        </div>
    );
}

export function Tile({ tile }: { tile: NumberTile }) {
    return (
        <>
            <p className="text-sm font-medium text-muted-foreground">
                {tile.title}
            </p>
            <p className="mt-1 flex items-baseline gap-2">
                <span className="text-3xl font-semibold tabular-nums">
                    {tile.empty ? '—' : shown(tile.value, tile.unit)}
                </span>
                {tile.goal !== null && (
                    <span className="text-sm text-muted-foreground">
                        {tile.lower_is_better ? 'goal under' : 'of'}{' '}
                        {shown(tile.goal, tile.unit)}
                    </span>
                )}
            </p>
            {tile.show === 'trend' && tile.trend.length > 1 && (
                <Trend values={tile.trend} />
            )}
            {tile.show === 'progress' && <Progress tile={tile} />}
            <p className="mt-2 text-sm text-muted-foreground">{tile.foot}</p>
        </>
    );
}

type Draft = {
    measure: string;
    period: string;
    whose: string;
    agent: string;
    goal: string;
    show: NumberTile['show'];
    seen_by: NumberTile['seen_by'];
};

function Segmented<T extends string>({
    value,
    options,
    onChange,
    label,
}: {
    value: T;
    options: [T, string][];
    onChange: (v: T) => void;
    label: string;
}) {
    return (
        <div
            role="radiogroup"
            aria-label={label}
            className="inline-flex flex-wrap gap-1 rounded-lg bg-muted p-1"
        >
            {options.map(([v, name]) => (
                <button
                    key={v}
                    type="button"
                    role="radio"
                    aria-checked={value === v}
                    onClick={() => onChange(v)}
                    className={`rounded-md px-3.5 py-2 text-sm font-semibold ${value === v ? 'bg-background shadow-sm' : 'text-muted-foreground hover:text-foreground'}`}
                >
                    {name}
                </button>
            ))}
        </div>
    );
}

/** "Add a number": six plain steps, with the number as it will look shown at the top while choosing. */
function NumberSheet({
    open,
    onOpenChange,
    choices,
    editing,
}: {
    open: boolean;
    onOpenChange: (o: boolean) => void;
    choices: NumberChoices;
    editing: NumberTile | null;
}) {
    const fresh = (): Draft => ({
        measure: editing?.measure ?? choices.measures[0]?.key ?? 'deals_closed',
        period: editing?.period ?? 'month',
        whose: editing?.whose ?? (choices.agents.length > 0 ? 'all' : 'me'),
        agent: '',
        goal:
            editing?.goal !== null && editing?.goal !== undefined
                ? String(editing.goal)
                : '',
        show: editing?.show ?? 'progress',
        seen_by: editing?.seen_by ?? 'me',
    });
    const [d, setD] = useState<Draft>(fresh);
    const [preview, setPreview] = useState<NumberTile | null>(null);
    const [saving, setSaving] = useState(false);
    const set = <K extends keyof Draft>(k: K, v: Draft[K]) =>
        setD((x) => ({ ...x, [k]: v }));

    useEffect(() => {
        if (!open) {
            return;
        }
        const q = new URLSearchParams({
            measure: d.measure,
            period: d.period,
            whose: d.whose,
            agent: d.agent,
            show: d.show,
            goal: d.goal,
        });
        const t = window.setTimeout(() => {
            getJson<{ tile: NumberTile | null }>(
                `/dashboard/numbers/preview?${q}`,
            )
                .then((r) => setPreview(r.tile))
                .catch(() => setPreview(null));
        }, 250);

        return () => window.clearTimeout(t);
    }, [open, d.measure, d.period, d.whose, d.agent, d.show, d.goal]);

    const save = () => {
        setSaving(true);
        const data = { ...d, goal: d.goal === '' ? null : d.goal };
        const done = {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
            onFinish: () => setSaving(false),
        };
        if (editing?.id) {
            router.put(`/dashboard/numbers/${editing.id}`, data, done);
        } else {
            router.post('/dashboard/numbers', data, done);
        }
    };

    const step = (n: number, title: string, body: React.ReactNode) => (
        <div className="grid gap-2.5 border-t py-4">
            <p className="flex items-center gap-2.5 font-semibold">
                <span className="grid size-6 place-items-center rounded-full bg-primary/10 text-xs font-bold text-primary-ink">
                    {n}
                </span>
                {title}
            </p>
            {body}
        </div>
    );

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent
                side="right"
                className="w-full gap-0 overflow-y-auto p-0 sm:max-w-[560px]"
            >
                <SheetHeader className="px-6 pt-6">
                    <SheetTitle className="text-xl">
                        {editing
                            ? 'Change this number'
                            : 'Add a number to your dashboard'}
                    </SheetTitle>
                    <SheetDescription>
                        Pick what to count. We work it out every day.
                    </SheetDescription>
                </SheetHeader>
                <div className="px-6 pb-6">
                    <div className="my-4 rounded-xl bg-muted/60 p-3">
                        <div className="rounded-lg border bg-card p-4">
                            {preview ? (
                                <Tile tile={preview} />
                            ) : (
                                <p className="text-sm text-muted-foreground">
                                    Working it out…
                                </p>
                            )}
                        </div>
                        <p className="mt-2 text-xs text-muted-foreground">
                            This is how it will look, using your real numbers.
                        </p>
                    </div>
                    {step(
                        1,
                        'What do you want to count?',
                        <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                            {choices.measures.map((m) => (
                                <button
                                    key={m.key}
                                    type="button"
                                    aria-pressed={d.measure === m.key}
                                    onClick={() => set('measure', m.key)}
                                    className={`rounded-lg border px-3 py-2.5 text-left text-sm font-medium ${d.measure === m.key ? 'border-primary bg-primary/10 text-primary-ink ring-1 ring-primary' : 'hover:bg-muted'}`}
                                >
                                    {m.label}
                                </button>
                            ))}
                        </div>,
                    )}
                    {step(
                        2,
                        'Whose work?',
                        <div className="grid gap-2">
                            <Segmented
                                label="Whose work"
                                value={d.whose}
                                onChange={(v) => set('whose', v)}
                                options={
                                    choices.agents.length > 0
                                        ? [
                                              ['all', 'Whole brokerage'],
                                              ['agent', 'One agent'],
                                              ['me', 'Just mine'],
                                          ]
                                        : [['me', 'Just mine']]
                                }
                            />
                            {d.whose === 'agent' && (
                                <select
                                    aria-label="Which agent"
                                    value={d.agent}
                                    onChange={(e) =>
                                        set('agent', e.target.value)
                                    }
                                    className="h-11 rounded-md border bg-background px-3"
                                >
                                    <option value="">Choose an agent</option>
                                    {choices.agents.map((a) => (
                                        <option key={a.ulid} value={a.ulid}>
                                            {a.name}
                                        </option>
                                    ))}
                                </select>
                            )}
                        </div>,
                    )}
                    <div className="grid gap-x-4 sm:grid-cols-2">
                        {step(
                            3,
                            'Over what time?',
                            <select
                                aria-label="Over what time"
                                value={d.period}
                                onChange={(e) => set('period', e.target.value)}
                                className="h-11 rounded-md border bg-background px-3"
                            >
                                {Object.entries(choices.periods).map(
                                    ([k, v]) => (
                                        <option key={k} value={k}>
                                            {v}
                                        </option>
                                    ),
                                )}
                            </select>,
                        )}
                        {step(
                            4,
                            'Your goal (optional)',
                            <input
                                inputMode="decimal"
                                aria-label="Your goal"
                                value={d.goal}
                                onChange={(e) =>
                                    set(
                                        'goal',
                                        e.target.value.replace(/[^0-9.]/g, ''),
                                    )
                                }
                                placeholder="For example 10"
                                className="h-11 rounded-md border bg-background px-3"
                            />,
                        )}
                    </div>
                    {step(
                        5,
                        'Show it as',
                        <Segmented
                            label="Show it as"
                            value={d.show}
                            onChange={(v) => set('show', v)}
                            options={[
                                ['number', 'Just the number'],
                                ['progress', 'Progress to goal'],
                                ['trend', 'Trend over time'],
                            ]}
                        />,
                    )}
                    {choices.canShare &&
                        step(
                            6,
                            'Who can see it?',
                            <div className="grid gap-1.5">
                                <Segmented
                                    label="Who can see it"
                                    value={d.seen_by}
                                    onChange={(v) => set('seen_by', v)}
                                    options={[
                                        ['me', 'Just me'],
                                        ['managers', 'Owners and managers'],
                                        ['everyone', 'Everyone'],
                                    ]}
                                />
                                <p className="text-sm text-muted-foreground">
                                    Each person sees it worked out for their own
                                    work. Agents never see the brokerage's
                                    figures.
                                </p>
                            </div>,
                        )}
                    <div className="flex justify-end gap-2 border-t pt-4">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="button"
                            onClick={save}
                            disabled={
                                saving ||
                                (d.whose === 'agent' && d.agent === '')
                            }
                        >
                            {editing ? (
                                <Check className="size-4" aria-hidden="true" />
                            ) : (
                                <Plus className="size-4" aria-hidden="true" />
                            )}
                            {editing ? 'Save changes' : 'Add to dashboard'}
                        </Button>
                    </div>
                </div>
            </SheetContent>
        </Sheet>
    );
}

/**
 * UX2 (owner's design, Dec 2026): "Your numbers": the figures this person chose, worked out for them every day.
 * "Edit dashboard" lets them change, move or take off their own numbers.
 */
export function YourNumbers({
    numbers,
    choices,
    editing,
    adding,
    onAddingChange,
}: {
    numbers: NumberTile[];
    choices: NumberChoices;
    editing: boolean;
    adding: boolean;
    onAddingChange: (o: boolean) => void;
}) {
    const [changing, setChanging] = useState<NumberTile | null>(null);
    const own = numbers.filter((n) => n.mine && n.id !== null);
    const move = (id: number, by: -1 | 1) => {
        const ids = own.map((n) => n.id as number);
        const at = ids.indexOf(id);
        const to = at + by;
        if (at < 0 || to < 0 || to >= ids.length) {
            return;
        }
        [ids[at], ids[to]] = [ids[to], ids[at]];
        router.post(
            '/dashboard/numbers/order',
            { ids },
            { preserveScroll: true },
        );
    };

    return (
        <section aria-labelledby="numbers-title" className="grid gap-2.5">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="numbers-title" className="text-[15px] font-semibold">
                    Your numbers
                </h2>
                <p className="text-sm text-muted-foreground">
                    {choices.canShare
                        ? 'You chose these. Agents see their own version.'
                        : 'You chose these. Only you see them.'}
                </p>
            </div>
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-[repeat(4,minmax(0,1fr))_150px]">
                {numbers.map((n, i) => (
                    <div
                        key={`${n.id ?? 'starter'}-${i}`}
                        className="relative rounded-xl border bg-card p-4 shadow-xs"
                    >
                        <Tile tile={n} />
                        {editing && n.mine && n.id !== null && (
                            <div className="mt-3 flex flex-wrap gap-1 border-t pt-3">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() => setChanging(n)}
                                >
                                    <Pencil
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    Change
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    aria-label="Move earlier"
                                    onClick={() => move(n.id as number, -1)}
                                >
                                    <ArrowUp
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    aria-label="Move later"
                                    onClick={() => move(n.id as number, 1)}
                                >
                                    <ArrowDown
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    aria-label="Take off my dashboard"
                                    onClick={() =>
                                        router.delete(
                                            `/dashboard/numbers/${n.id}`,
                                            {
                                                preserveScroll: true,
                                            },
                                        )
                                    }
                                >
                                    <Trash2
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                </Button>
                            </div>
                        )}
                        {editing && n.id === null && i === 0 && (
                            <p className="mt-3 border-t pt-3 text-sm text-muted-foreground">
                                These are starter numbers. Add your own to
                                change them.
                            </p>
                        )}
                    </div>
                ))}
                <button
                    type="button"
                    onClick={() => onAddingChange(true)}
                    className="flex min-h-32 flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed text-[15px] font-semibold text-primary-ink hover:bg-primary/5"
                >
                    <Plus className="size-5" aria-hidden="true" />
                    Add a number
                </button>
            </div>
            <NumberSheet
                key={changing?.id ?? (adding ? 'new' : 'closed')}
                open={adding || changing !== null}
                onOpenChange={(o) => {
                    if (!o) {
                        onAddingChange(false);
                        setChanging(null);
                    }
                }}
                choices={choices}
                editing={changing}
            />
        </section>
    );
}
