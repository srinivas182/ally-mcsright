import { Head, Link, router, useForm } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { cn } from '@/lib/utils';

type Stage = {
    ulid: string;
    name: string;
    outcome: 'won' | 'lost' | null;
    probability: number | null;
    under_contract: boolean;
    open: number;
    entry_task: string | null;
    entry_task_days: number;
    entry_plan: string | null;
};
type Plan = { ulid: string; name: string };
type Pipeline = {
    ulid: string;
    name: string;
    kind: 'buyer' | 'seller' | 'other';
    private: boolean;
    canChange: boolean;
    stages: Stage[];
};
type Props = {
    pipelines: Pipeline[];
    plans: Plan[];
    canManage: boolean;
    agentsMayOwn: boolean;
    canMakePrivate: boolean;
};

const kinds = { buyer: 'Buyers', seller: 'Sellers', other: 'Other' } as const;
const keep = { preserveScroll: true, preserveState: true };

/**
 * OP1: CRM › Pipelines. The brokerage's pipelines (owners and staff) and an agent's own private ones: stages in order,
 * how likely each is to close, and which stage means "Under contract".
 */
export default function Pipelines({
    pipelines,
    plans,
    canManage,
    agentsMayOwn,
    canMakePrivate,
}: Props) {
    // One pipeline open at a time (the only one, when there is just one); the rest stay folded.
    const [open, setOpen] = useState<string | null>(
        pipelines.length === 1 ? pipelines[0].ulid : null,
    );
    const add = useForm({
        name: '',
        kind: 'buyer',
        private: !canManage,
    });

    return (
        <>
            <Head title="Pipelines" />
            <div className="mx-auto flex w-full max-w-4xl flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    title="Pipelines"
                    description="The stages your opportunities move through. Moving a card into the Under contract stage starts the transaction. A stage can also give the agent a task or start a follow-up plan when a card arrives."
                    actions={
                        <Button variant="outline" asChild>
                            <Link href="/opportunities">Open the board</Link>
                        </Button>
                    }
                />

                {(canManage || canMakePrivate) && (
                    <form
                        className="grid gap-3 rounded-lg border p-4 text-sm md:grid-cols-[1fr_auto_auto_auto] md:items-end"
                        onSubmit={(e) => {
                            e.preventDefault();
                            add.post('/pipelines', {
                                ...keep,
                                onSuccess: () => add.reset('name'),
                            });
                        }}
                    >
                        <label className="grid gap-1">
                            New pipeline
                            <Input
                                value={add.data.name}
                                placeholder="e.g. Rentals, Investors, Relocation"
                                maxLength={80}
                                onChange={(e) =>
                                    add.setData('name', e.target.value)
                                }
                            />
                        </label>
                        <label className="grid gap-1">
                            Starts with stages for
                            <select
                                className="h-9 rounded-md border bg-background px-2"
                                value={add.data.kind}
                                onChange={(e) =>
                                    add.setData('kind', e.target.value)
                                }
                            >
                                {Object.entries(kinds).map(([k, v]) => (
                                    <option key={k} value={k}>
                                        {v}
                                    </option>
                                ))}
                            </select>
                        </label>
                        {canManage && canMakePrivate ? (
                            <label className="flex items-center gap-2">
                                <input
                                    type="checkbox"
                                    checked={add.data.private}
                                    onChange={(e) =>
                                        add.setData('private', e.target.checked)
                                    }
                                />
                                Only for me
                            </label>
                        ) : (
                            <span className="text-muted-foreground">
                                {canManage
                                    ? 'For the whole brokerage'
                                    : 'Only you will see it'}
                            </span>
                        )}
                        <Button
                            type="submit"
                            disabled={add.processing || add.data.name === ''}
                        >
                            Add pipeline
                        </Button>
                        {Object.values(add.errors)[0] && (
                            <p className="text-destructive md:col-span-4">
                                {Object.values(add.errors)[0]}
                            </p>
                        )}
                    </form>
                )}

                {canManage && (
                    <label className="flex items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            checked={agentsMayOwn}
                            onChange={(e) =>
                                router.post(
                                    '/pipelines/agents',
                                    { on: e.target.checked },
                                    keep,
                                )
                            }
                        />
                        Agents may make their own private pipelines
                    </label>
                )}

                <p className="text-sm text-muted-foreground">
                    Press a pipeline to see and change its stages.
                </p>
                <div className="grid gap-2">
                    {pipelines.map((p) => (
                        <PipelineCard
                            key={p.ulid}
                            pipeline={p}
                            plans={plans}
                            open={open === p.ulid}
                            onToggle={() =>
                                setOpen(open === p.ulid ? null : p.ulid)
                            }
                        />
                    ))}
                </div>
            </div>
        </>
    );
}

function PipelineCard({
    pipeline,
    plans,
    open,
    onToggle,
}: {
    pipeline: Pipeline;
    plans: Plan[];
    open: boolean;
    onToggle: () => void;
}) {
    const [name, setName] = useState(pipeline.name);
    const [newStage, setNewStage] = useState('');
    const order = pipeline.stages.map((s) => s.ulid);
    const swap = (i: number, j: number) => {
        const next = [...order];
        [next[i], next[j]] = [next[j], next[i]];
        router.post(
            `/pipelines/${pipeline.ulid}/reorder`,
            { stages: next },
            keep,
        );
    };

    const cards = pipeline.stages.reduce((n, st) => n + st.open, 0);
    const summary = (
        <button
            type="button"
            aria-expanded={open}
            onClick={onToggle}
            className="flex w-full flex-wrap items-center gap-2 text-left"
        >
            <ChevronRight
                aria-hidden="true"
                className={cn(
                    'size-4 shrink-0 transition-transform',
                    open && 'rotate-90',
                )}
            />
            <span className="text-base font-semibold">{pipeline.name}</span>
            <Badge variant="outline">{kinds[pipeline.kind]}</Badge>
            <Badge variant={pipeline.private ? 'secondary' : 'outline'}>
                {pipeline.private ? 'Only you' : 'Whole brokerage'}
            </Badge>
            <span className="ml-auto text-muted-foreground">
                {pipeline.stages.length} stages · {cards} open{' '}
                {cards === 1 ? 'card' : 'cards'}
            </span>
        </button>
    );

    if (!open) {
        return (
            <section className="grid gap-2 rounded-lg border p-3 text-sm hover:bg-muted/30">
                {summary}
                <p className="truncate pl-6 text-muted-foreground">
                    {pipeline.stages.map((st) => st.name).join(' → ')}
                </p>
            </section>
        );
    }

    return (
        <section className="grid gap-3 rounded-lg border border-primary/40 p-4 text-sm">
            {summary}
            <div className="flex flex-wrap items-center gap-2 border-t pt-3">
                {pipeline.canChange ? (
                    <Input
                        aria-label="Pipeline name"
                        className="w-60 font-semibold"
                        value={name}
                        maxLength={80}
                        onChange={(e) => setName(e.target.value)}
                        onBlur={() =>
                            name !== pipeline.name &&
                            router.patch(
                                `/pipelines/${pipeline.ulid}`,
                                { name },
                                keep,
                            )
                        }
                    />
                ) : null}
                <Button variant="outline" size="sm" asChild>
                    <Link href={`/opportunities?pipeline=${pipeline.ulid}`}>
                        Open its board
                    </Link>
                </Button>
                {pipeline.canChange && (
                    <Button
                        variant="ghost"
                        size="sm"
                        className="ml-auto text-destructive"
                        onClick={() =>
                            router.delete(`/pipelines/${pipeline.ulid}`, keep)
                        }
                    >
                        Remove pipeline
                    </Button>
                )}
            </div>
            {!pipeline.canChange && (
                <p className="text-muted-foreground">
                    Your broker sets up the brokerage's pipelines.
                </p>
            )}
            <ol className="grid gap-2">
                {pipeline.stages.map((s, i) => (
                    <StageRow
                        key={s.ulid}
                        stage={s}
                        pipeline={pipeline}
                        plans={plans}
                        first={i === 0}
                        last={i === pipeline.stages.length - 1}
                        up={() => swap(i, i - 1)}
                        down={() => swap(i, i + 1)}
                    />
                ))}
            </ol>
            {pipeline.canChange && (
                <form
                    className="flex flex-wrap gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        router.post(
                            `/pipelines/${pipeline.ulid}/stages`,
                            { name: newStage },
                            { ...keep, onSuccess: () => setNewStage('') },
                        );
                    }}
                >
                    <Input
                        aria-label="New stage name"
                        className="w-60"
                        placeholder="Add a stage, e.g. Pre-approved"
                        maxLength={60}
                        value={newStage}
                        onChange={(e) => setNewStage(e.target.value)}
                    />
                    <Button
                        type="submit"
                        variant="outline"
                        disabled={newStage.trim() === ''}
                    >
                        Add stage
                    </Button>
                </form>
            )}
        </section>
    );
}

function StageRow({
    stage,
    pipeline,
    plans,
    first,
    last,
    up,
    down,
}: {
    stage: Stage;
    pipeline: Pipeline;
    plans: Plan[];
    first: boolean;
    last: boolean;
    up: () => void;
    down: () => void;
}) {
    const [name, setName] = useState(stage.name);
    const [pct, setPct] = useState(
        stage.probability === null ? '' : String(stage.probability),
    );
    const [moveTo, setMoveTo] = useState('');
    const [task, setTask] = useState(stage.entry_task ?? '');
    const [days, setDays] = useState(String(stage.entry_task_days));
    const can = pipeline.canChange;
    const save = (data: Record<string, string | number | boolean | null>) =>
        router.patch(`/stages/${stage.ulid}/settings`, data, keep);
    const others = pipeline.stages.filter((s) => s.ulid !== stage.ulid);

    return (
        <li className="flex flex-wrap items-center gap-2 rounded-md border p-2">
            {can ? (
                <Input
                    aria-label="Stage name"
                    className="w-52"
                    value={name}
                    maxLength={60}
                    onChange={(e) => setName(e.target.value)}
                    onBlur={() => name !== stage.name && save({ name })}
                />
            ) : (
                <span className="w-52 font-medium">{stage.name}</span>
            )}
            {stage.outcome && (
                <Badge variant="outline">
                    {stage.outcome === 'won' ? 'Won' : 'Lost'}
                </Badge>
            )}
            <label className="flex items-center gap-1">
                <span className="text-muted-foreground">Likely to close</span>
                <Input
                    aria-label={`${stage.name}: likely to close (%)`}
                    className="w-16"
                    inputMode="numeric"
                    disabled={!can}
                    value={pct}
                    onChange={(e) =>
                        setPct(e.target.value.replace(/[^0-9]/g, ''))
                    }
                    onBlur={() =>
                        pct !== String(stage.probability ?? '') &&
                        save({ probability: pct === '' ? null : Number(pct) })
                    }
                />
                %
            </label>
            {stage.outcome === null && (
                <label className="flex items-center gap-1">
                    <input
                        type="radio"
                        name={`uc-${pipeline.ulid}`}
                        disabled={!can}
                        checked={stage.under_contract}
                        onChange={() => save({ under_contract: true })}
                    />
                    Under contract
                </label>
            )}
            <span className="text-muted-foreground">{stage.open} open</span>
            {can && (
                <span className="ml-auto flex flex-wrap items-center gap-1">
                    <Button
                        variant="ghost"
                        size="sm"
                        disabled={first}
                        aria-label={`Move ${stage.name} up`}
                        onClick={up}
                    >
                        ↑
                    </Button>
                    <Button
                        variant="ghost"
                        size="sm"
                        disabled={last}
                        aria-label={`Move ${stage.name} down`}
                        onClick={down}
                    >
                        ↓
                    </Button>
                    {stage.outcome === null && (
                        <>
                            <select
                                aria-label={`Move ${stage.name}'s cards to`}
                                className="h-8 rounded-md border bg-background px-1"
                                value={moveTo}
                                onChange={(e) => setMoveTo(e.target.value)}
                            >
                                <option value="">
                                    Remove: move its cards to…
                                </option>
                                {others.map((o) => (
                                    <option key={o.ulid} value={o.ulid}>
                                        {o.name}
                                    </option>
                                ))}
                            </select>
                            <Button
                                variant="ghost"
                                size="sm"
                                className="text-destructive"
                                disabled={moveTo === ''}
                                onClick={() =>
                                    router.delete(`/stages/${stage.ulid}`, {
                                        ...keep,
                                        data: { move_to: moveTo },
                                    })
                                }
                            >
                                Remove stage
                            </Button>
                        </>
                    )}
                </span>
            )}
            {stage.outcome === null &&
                (can || stage.entry_task || stage.entry_plan) && (
                    <details className="w-full border-t pt-2 text-muted-foreground">
                        <summary className="cursor-pointer">
                            When a card arrives:{' '}
                            {stage.entry_task || stage.entry_plan
                                ? [
                                      stage.entry_task &&
                                          `task "${stage.entry_task}"`,
                                      stage.entry_plan &&
                                          `plan "${plans.find((p) => p.ulid === stage.entry_plan)?.name ?? 'follow-up'}"`,
                                  ]
                                      .filter(Boolean)
                                      .join(' and ')
                                : can
                                  ? 'nothing yet (press to add a task or a plan)'
                                  : 'nothing'}
                        </summary>
                        <div className="mt-2 flex flex-wrap items-center gap-2">
                            <Input
                                aria-label={`${stage.name}: task for the agent`}
                                className="h-8 w-56"
                                placeholder="Task for the agent, e.g. Send the CMA"
                                maxLength={160}
                                disabled={!can}
                                value={task}
                                onChange={(e) => setTask(e.target.value)}
                                onBlur={() =>
                                    task !== (stage.entry_task ?? '') &&
                                    save({
                                        entry_task: task === '' ? null : task,
                                    })
                                }
                            />
                            <label className="flex items-center gap-1">
                                due in
                                <Input
                                    aria-label={`${stage.name}: task due in days`}
                                    className="h-8 w-14"
                                    inputMode="numeric"
                                    disabled={!can}
                                    value={days}
                                    onChange={(e) =>
                                        setDays(
                                            e.target.value.replace(
                                                /[^0-9]/g,
                                                '',
                                            ),
                                        )
                                    }
                                    onBlur={() =>
                                        days !==
                                            String(stage.entry_task_days) &&
                                        save({
                                            entry_task_days: Number(days || 0),
                                        })
                                    }
                                />
                                days
                            </label>
                            {plans.length > 0 && (
                                <select
                                    aria-label={`${stage.name}: follow-up plan`}
                                    className="h-8 rounded-md border bg-background px-1"
                                    disabled={!can}
                                    value={stage.entry_plan ?? ''}
                                    onChange={(e) =>
                                        save({
                                            entry_plan:
                                                e.target.value === ''
                                                    ? null
                                                    : e.target.value,
                                        })
                                    }
                                >
                                    <option value="">No follow-up plan</option>
                                    {plans.map((p) => (
                                        <option key={p.ulid} value={p.ulid}>
                                            Start plan: {p.name}
                                        </option>
                                    ))}
                                </select>
                            )}
                        </div>
                    </details>
                )}
        </li>
    );
}
