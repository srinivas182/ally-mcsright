import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { usd } from '@/lib/cents';

type Earnings = {
    floor_cents: number;
    commission_percent: string;
    commission_cents: number;
    markup_cents: number;
    total_cents: number;
    rightally_cents: number;
};
type Plan = {
    ulid: string;
    name: string;
    description: string | null;
    features: string[];
    list_cents: number;
    floor_cents: number;
    price_cents: number;
    offered: boolean;
    default: boolean;
    pending: string | null;
    earnings: Earnings;
};
type Props = {
    model: string;
    mayChoose: boolean;
    agents: { ulid: string; name: string }[];
    policy: string;
    payingAgents: number;
    plans: Plan[];
    featureNames: Record<string, string>;
    covered?: {
        total: number;
        used: number;
        left: number;
        plans: { ulid: string; name: string; price_cents: number }[];
        agents: { ulid: string; name: string; plan: string }[];
        invited?: { ulid: string; name: string; email: string; plan: string }[];
    };
    paidByBrokerage?: {
        ulid: string;
        name: string;
        plan: string;
        sponsored: boolean;
        brokerage_cents: number;
        price_cents: number;
    }[];
};

function PlanRow({ plan }: { plan: Plan }) {
    const [price, setPrice] = useState(String(plan.price_cents / 100));
    const [offered, setOffered] = useState(plan.offered);
    const cents = Math.round(Number(price) * 100);
    const markup = Math.max(0, cents - plan.floor_cents);
    // QA 16 Dec (Dinakar BUG-011): a price outside floor..public price is said at once, and never previewed as earnings.
    const outside = cents < plan.floor_cents || cents > plan.list_cents;
    const [error, setError] = useState<string | null>(null);

    return (
        <li className="grid min-w-0 gap-2 overflow-hidden rounded-lg border p-4 text-sm break-words">
            <span className="flex items-center gap-2 font-semibold">
                {plan.name}
                {plan.default && <Badge>Default</Badge>}
            </span>
            <span className="text-muted-foreground">
                Floor {usd(plan.floor_cents)} · public price{' '}
                {usd(plan.list_cents)} a month
            </span>
            <span className="flex flex-wrap items-center gap-2">
                Your agents pay $
                <Input
                    aria-label={`Price for ${plan.name}`}
                    type="number"
                    min={plan.floor_cents / 100}
                    max={plan.list_cents / 100}
                    step="0.01"
                    className="w-28"
                    value={price}
                    onChange={(e) => setPrice(e.target.value)}
                />
                / month
                <label className="flex items-center gap-1">
                    <input
                        type="checkbox"
                        className="size-4"
                        checked={offered}
                        onChange={(e) => setOffered(e.target.checked)}
                    />{' '}
                    Offer this plan
                </label>
            </span>
            {outside ? (
                <span role="alert" className="text-destructive">
                    Choose a price from {usd(plan.floor_cents)} (your floor) to{' '}
                    {usd(plan.list_cents)} (the public price).
                </span>
            ) : (
                <span>
                    You earn about{' '}
                    <strong>
                        {usd(plan.earnings.commission_cents + markup)}
                    </strong>{' '}
                    per paying agent a month ({plan.earnings.commission_percent}
                    % of the floor = {usd(plan.earnings.commission_cents)}, plus{' '}
                    {usd(markup)} markup).
                </span>
            )}
            {error && !outside && (
                <span role="alert" className="text-destructive">
                    {error}
                </span>
            )}
            {plan.pending && (
                <span className="text-xs text-muted-foreground">
                    A price increase reaches existing agents on{' '}
                    {new Date(plan.pending).toLocaleDateString('en-US')}.
                </span>
            )}
            <span className="flex gap-2">
                <Button
                    size="sm"
                    disabled={outside}
                    onClick={() =>
                        router.post(
                            `/settings/agent-plans/${plan.ulid}`,
                            { price, offered },
                            {
                                preserveScroll: true,
                                onSuccess: () => setError(null),
                                onError: (e) =>
                                    setError(
                                        Object.values(e)[0] ??
                                            'The price could not be saved.',
                                    ),
                            },
                        )
                    }
                >
                    Save price
                </Button>
                {!plan.default && (
                    <Button
                        size="sm"
                        variant="ghost"
                        onClick={() =>
                            router.post(
                                `/settings/agent-plans/${plan.ulid}`,
                                { price, offered: true, default: true },
                                { preserveScroll: true },
                            )
                        }
                    >
                        Make default for new agents
                    </Button>
                )}
            </span>
        </li>
    );
}

/** Who pays RightAlly, what agents without a plan can use, and the brokerage's agent prices. */
export default function AgentPlans({
    model,
    agents,
    mayChoose,
    policy,
    payingAgents,
    plans,
    covered,
    paidByBrokerage = [],
}: Props) {
    const form = useForm({ model, policy });
    const sponsor = useForm({ agent: '', plan: '' });
    const subsidy = useForm({ agent: '', amount: '' });
    const [stopping, setStopping] = useState<string | null>(null);
    // QA 18 Dec (Lakshmi B086): agents the brokerage pays for in full aren't counted as paying.
    const selfPaying = Math.max(
        0,
        payingAgents - paidByBrokerage.filter((a) => a.sponsored).length,
    );

    return (
        <>
            <Head title="Agent plans" />
            <div className="flex flex-col gap-4 p-4 md:p-6">
                <PageHeader
                    title="Agent plans"
                    description={`${selfPaying} ${selfPaying === 1 ? 'agent pays' : 'agents pay'} for their own plan${paidByBrokerage.length > 0 ? `; your brokerage pays for ${paidByBrokerage.length}` : ''}. You have no liability for what agents pay: they pay RightAlly directly.`}
                />
                <form
                    className="grid gap-2 rounded-lg border p-4 text-sm"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post('/settings/agent-plans', {
                            preserveScroll: true,
                        });
                    }}
                >
                    {mayChoose ? (
                        <>
                            <label className="flex items-center gap-2">
                                <input
                                    type="radio"
                                    name="model"
                                    checked={
                                        form.data.model === 'brokerage_pays'
                                    }
                                    onChange={() =>
                                        form.setData('model', 'brokerage_pays')
                                    }
                                />{' '}
                                The brokerage pays for everyone
                            </label>
                            <label className="flex items-center gap-2">
                                <input
                                    type="radio"
                                    name="model"
                                    checked={form.data.model === 'agent_pays'}
                                    onChange={() =>
                                        form.setData('model', 'agent_pays')
                                    }
                                />{' '}
                                Agents pay RightAlly directly (you earn from
                                every paying agent)
                            </label>
                        </>
                    ) : (
                        <p>
                            {model === 'agent_pays'
                                ? 'Your agents pay RightAlly directly. You have no contract or liability for their fees, and you earn from every paying agent.'
                                : 'Your brokerage pays RightAlly for its agents.'}
                        </p>
                    )}
                    {form.data.model === 'agent_pays' && (
                        <span className="flex flex-wrap items-center gap-2 pl-6">
                            Agents without a plan:
                            <select
                                aria-label="Agents without a plan"
                                className="rounded border bg-background px-2 py-1"
                                value={form.data.policy}
                                onChange={(e) =>
                                    form.setData('policy', e.target.value)
                                }
                            >
                                <option value="minimal">
                                    keep the basics (statements, deals,
                                    documents, training)
                                </option>
                                <option value="blocked">
                                    must choose a plan first
                                </option>
                            </select>
                        </span>
                    )}
                    <Button
                        type="submit"
                        className="justify-self-start"
                        disabled={form.processing}
                    >
                        Save
                    </Button>
                </form>
                <ul className="grid gap-3 lg:grid-cols-2">
                    {plans.map((p) => (
                        <PlanRow key={p.ulid} plan={p} />
                    ))}
                </ul>
                {covered && covered.total > 0 && (
                    <CoveredSeats covered={covered} agents={agents} />
                )}
                {model === 'agent_pays' && (
                    <form
                        className="flex flex-wrap items-center gap-2 rounded-lg border p-4 text-sm"
                        onSubmit={(e) => {
                            e.preventDefault();
                            sponsor.post('/settings/agent-plans-sponsor', {
                                preserveScroll: true,
                            });
                        }}
                    >
                        {/* QA 17 Dec (Deeksha B027): how long it runs, how it is billed and how to stop it. */}
                        <p className="w-full text-muted-foreground">
                            Runs every month until you stop it under &quot;Plans
                            your brokerage pays for&quot;. It is added to your
                            monthly RightAlly invoice. If the agent pays by card
                            now, their own payments stop at the end of the month
                            they paid for (no refund for that month).
                        </p>
                        Sponsor an agent (they pay nothing; you pay
                        RightAlly&apos;s share of their plan):
                        <select
                            aria-label="Agent to sponsor"
                            className="rounded border bg-background px-2 py-1.5"
                            value={sponsor.data.agent}
                            onChange={(e) =>
                                sponsor.setData('agent', e.target.value)
                            }
                        >
                            <option value="">Agent…</option>
                            {agents.map((a) => (
                                <option key={a.ulid} value={a.ulid}>
                                    {a.name}
                                </option>
                            ))}
                        </select>
                        <select
                            aria-label="Plan to sponsor"
                            className="rounded border bg-background px-2 py-1.5"
                            value={sponsor.data.plan}
                            onChange={(e) =>
                                sponsor.setData('plan', e.target.value)
                            }
                        >
                            <option value="">Plan…</option>
                            {plans
                                .filter((p) => p.offered)
                                .map((p) => (
                                    <option key={p.ulid} value={p.ulid}>
                                        {p.name}
                                    </option>
                                ))}
                        </select>
                        <Button
                            type="submit"
                            variant="outline"
                            disabled={!sponsor.data.agent || !sponsor.data.plan}
                        >
                            Sponsor
                        </Button>
                        {/* QA 19 Dec (Lakshmi B070): say why sponsoring was refused. */}
                        {Object.values(sponsor.errors)[0] && (
                            <p
                                role="alert"
                                className="w-full text-sm text-destructive"
                            >
                                {Object.values(sponsor.errors)[0]}
                            </p>
                        )}
                    </form>
                )}
                {model === 'agent_pays' && (
                    <form
                        className="flex flex-wrap items-center gap-2 rounded-lg border p-4 text-sm"
                        onSubmit={(e) => {
                            e.preventDefault();
                            subsidy.post('/settings/agent-plans-subsidy', {
                                preserveScroll: true,
                            });
                        }}
                    >
                        <p className="w-full text-muted-foreground">
                            Runs every month until you set it to $0 or stop it
                            under &quot;Plans your brokerage pays for&quot;. The
                            agent pays the rest by card; your part is added to
                            your monthly RightAlly invoice.
                        </p>
                        Pay part of an agent's plan: $
                        <input
                            aria-label="Subsidy per month ($)"
                            type="number"
                            min={0}
                            step="0.01"
                            className="w-28 rounded-md border bg-background px-2 py-1.5"
                            value={subsidy.data.amount}
                            onChange={(e) =>
                                subsidy.setData('amount', e.target.value)
                            }
                        />
                        a month for
                        <select
                            aria-label="Agent to subsidise"
                            className="rounded border bg-background px-2 py-1.5"
                            value={subsidy.data.agent}
                            onChange={(e) =>
                                subsidy.setData('agent', e.target.value)
                            }
                        >
                            <option value="">Agent…</option>
                            {agents.map((a) => (
                                <option key={a.ulid} value={a.ulid}>
                                    {a.name}
                                </option>
                            ))}
                        </select>
                        <Button
                            type="submit"
                            variant="outline"
                            disabled={!subsidy.data.agent}
                        >
                            Save subsidy
                        </Button>
                        {(subsidy.errors as Record<string, string | undefined>)
                            .subsidy && (
                            <p role="alert" className="w-full text-destructive">
                                {
                                    (
                                        subsidy.errors as Record<
                                            string,
                                            string | undefined
                                        >
                                    ).subsidy
                                }
                            </p>
                        )}
                    </form>
                )}
                {/* QA 16 Dec (Lakshmi B045): who the brokerage pays for, how much, and a way to stop. */}
                {model === 'agent_pays' && (
                    <section className="grid gap-2 rounded-lg border p-4 text-sm">
                        <h2 className="font-semibold">
                            Plans your brokerage pays for
                        </h2>
                        {paidByBrokerage.length === 0 ? (
                            <p className="text-muted-foreground">
                                None yet. Sponsored plans and the part you pay
                                of an agent's plan show here, and on your
                                RightAlly bill each month.
                            </p>
                        ) : (
                            <ul className="grid gap-2">
                                {/* Owner's decision (19 Dec 2026): a sponsored plan costs the brokerage only RightAlly's share. */}
                                {paidByBrokerage.some((a) => a.sponsored) && (
                                    <li className="text-muted-foreground">
                                        For a plan you sponsor you pay only
                                        RightAlly&apos;s share: the plan&apos;s
                                        floor price minus the commission you
                                        would earn on it. That is why it is less
                                        than the price your agents see.
                                    </li>
                                )}
                                {paidByBrokerage.map((a) => (
                                    <li
                                        key={a.ulid}
                                        className="flex flex-wrap items-center justify-between gap-2"
                                    >
                                        <span>
                                            {a.name}, {a.plan}:{' '}
                                            {a.sponsored
                                                ? `you pay $${(a.brokerage_cents / 100).toFixed(2)} a month; ${a.name.split(' ')[0]} pays nothing`
                                                : `you pay $${(a.brokerage_cents / 100).toFixed(2)} of $${(a.price_cents / 100).toFixed(2)} a month`}
                                        </span>
                                        {/* QA 18 Dec (Lakshmi B075): asked first, saying what happens to the agent. */}
                                        {stopping === a.ulid ? (
                                            <span className="flex flex-wrap items-center gap-2">
                                                <span className="text-muted-foreground">
                                                    {a.sponsored
                                                        ? `${a.name} will have to choose a plan and pay for it themselves.`
                                                        : `${a.name} will pay the whole plan from their next payment.`}
                                                </span>
                                                <Button
                                                    size="sm"
                                                    variant="destructive"
                                                    onClick={() => {
                                                        setStopping(null);
                                                        if (a.sponsored) {
                                                            router.delete(
                                                                `/settings/agent-plans-sponsor/${a.ulid}`,
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            );
                                                        } else {
                                                            router.post(
                                                                '/settings/agent-plans-subsidy',
                                                                {
                                                                    agent: a.ulid,
                                                                    amount: 0,
                                                                },
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            );
                                                        }
                                                    }}
                                                >
                                                    Yes, stop paying
                                                </Button>
                                                <Button
                                                    size="sm"
                                                    variant="ghost"
                                                    onClick={() =>
                                                        setStopping(null)
                                                    }
                                                >
                                                    Keep paying
                                                </Button>
                                            </span>
                                        ) : (
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() =>
                                                    setStopping(a.ulid)
                                                }
                                            >
                                                Stop paying for this
                                            </Button>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                )}
            </div>
        </>
    );
}

AgentPlans.layout = {
    breadcrumbs: [{ title: 'Agent plans', href: '/settings/agent-plans' }],
};

/**
 * B4: the agent seats the brokerage's package covers. The broker gives them to the agents they choose, at any seat
 * level; those agents add no card. Every other agent pays for their own seat.
 */
function CoveredSeats({
    covered,
    agents,
}: {
    covered: NonNullable<Props['covered']>;
    agents: Props['agents'];
}) {
    const form = useForm({ agent: '', plan: covered.plans[0]?.ulid ?? '' });
    const coveredUlids = covered.agents.map((a) => a.ulid);

    return (
        <section className="grid gap-3 rounded-lg border p-4 text-sm">
            <div>
                <h2 className="text-base font-semibold">
                    Seats your package covers: {covered.used} of {covered.total}{' '}
                    in use
                </h2>
                <p className="text-muted-foreground">
                    Agents in these seats add no card and pay nothing. Every
                    other agent pays for their own seat. You can also give a
                    covered seat when you invite an agent (People › Invite).
                </p>
            </div>
            {covered.agents.length > 0 && (
                <ul className="grid gap-2">
                    {covered.agents.map((a) => (
                        <li
                            key={a.ulid}
                            className="flex flex-wrap items-center gap-2 rounded-md border p-2"
                        >
                            <span className="font-medium">{a.name}</span>
                            <Badge variant="outline">{a.plan}</Badge>
                            <Button
                                size="sm"
                                variant="ghost"
                                className="ml-auto text-destructive"
                                onClick={() =>
                                    router.delete(
                                        `/settings/covered-seats/${a.ulid}`,
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Take the seat back
                            </Button>
                        </li>
                    ))}
                </ul>
            )}
            {(covered.invited ?? []).length > 0 && (
                <ul
                    className="grid gap-2"
                    aria-label="Seats held by invitations"
                >
                    {(covered.invited ?? []).map((a) => (
                        <li
                            key={a.ulid}
                            className="flex flex-wrap items-center gap-2 rounded-md border border-dashed p-2"
                        >
                            <span className="font-medium">{a.name}</span>
                            <Badge variant="outline">{a.plan}</Badge>
                            <span className="text-muted-foreground">
                                Invited, not joined yet: the seat is kept for
                                them.
                            </span>
                            <Button
                                size="sm"
                                variant="ghost"
                                className="ml-auto text-destructive"
                                onClick={() =>
                                    router.post(
                                        `/users/invitations/${a.ulid}/revoke`,
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Cancel the invitation and free the seat
                            </Button>
                        </li>
                    ))}
                </ul>
            )}
            {covered.left > 0 ? (
                <form
                    className="flex flex-wrap items-center gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post('/settings/covered-seats', {
                            preserveScroll: true,
                            onSuccess: () => form.reset('agent'),
                        });
                    }}
                >
                    <select
                        aria-label="Agent to cover"
                        className="h-9 rounded-md border bg-background px-2"
                        value={form.data.agent}
                        onChange={(e) => form.setData('agent', e.target.value)}
                    >
                        <option value="">Choose an agent…</option>
                        {agents
                            .filter((a) => !coveredUlids.includes(a.ulid))
                            .map((a) => (
                                <option key={a.ulid} value={a.ulid}>
                                    {a.name}
                                </option>
                            ))}
                    </select>
                    <select
                        aria-label="Seat level"
                        className="h-9 rounded-md border bg-background px-2"
                        value={form.data.plan}
                        onChange={(e) => form.setData('plan', e.target.value)}
                    >
                        {covered.plans.map((p) => (
                            <option key={p.ulid} value={p.ulid}>
                                {p.name}
                            </option>
                        ))}
                    </select>
                    <Button
                        type="submit"
                        size="sm"
                        disabled={form.processing || form.data.agent === ''}
                    >
                        Cover their seat ({covered.left} left)
                    </Button>
                    {form.errors.agent && (
                        <p role="alert" className="w-full text-destructive">
                            {form.errors.agent}
                        </p>
                    )}
                </form>
            ) : (
                <p className="text-muted-foreground">
                    All {covered.total} covered seats are in use. Take one back
                    to give it to another agent.
                </p>
            )}
        </section>
    );
}
