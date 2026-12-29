import { Head, Link, router, useForm } from '@inertiajs/react';

import { Input } from '@/components/ui/input';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { PageHeader } from '@/components/ui/page-header';

type Issue = { level: string; text: string };
type Props = {
    dashboard: {
        agents: { ulid: string; name: string; issues: Issue[] }[];
        counts: Record<string, number>;
    };
    settings: { guard_licence: boolean; eo_required: boolean };
    isOwner: boolean;
    requests: {
        ulid: string;
        agent: string | null;
        kind: string;
        submitted_at: string;
    }[];
    agreements: Record<
        'agreement' | 'policy',
        { title: string; version: number; body: string } | null
    >;
    ceRules: {
        state: string;
        hours: string;
        cycle_months: number;
        topics: { topic: string; hours: string }[];
    }[];
};

const tiles: [string, string][] = [
    ['expired', 'Expired'],
    ['within_30', 'Within 30 days'],
    ['within_60', 'Within 60 days'],
    ['within_90', 'Within 90 days'],
    ['missing', 'Missing records'],
    ['unverified', 'Unverified licenses'],
];
const tone: Record<string, 'destructive' | 'outline' | 'secondary'> = {
    expired: 'destructive',
    within_30: 'destructive',
    missing: 'destructive',
    within_60: 'outline',
    within_90: 'outline',
    unverified: 'secondary',
};

/** Licences, E&O, memberships and documents for every agent, and the licence guard. */
export default function RosterIndex({
    dashboard,
    settings,
    isOwner,
    requests,
    agreements,
    ceRules,
}: Props) {
    const save = (patch: Partial<Props['settings']>) =>
        router.post(
            '/roster/settings',
            { ...settings, ...patch },
            { preserveScroll: true },
        );

    return (
        <>
            <Head title="Roster and compliance" />
            <div className="flex max-w-5xl flex-col gap-4 p-4 md:p-6">
                <PageHeader
                    title="Roster and compliance"
                    description="Every agent's licenses, E&O, memberships and documents — and what needs attention."
                    actions={
                        <span className="flex gap-3 text-sm">
                            <Link className="underline" href="/roster/licenses">
                                License expiry dates
                            </Link>
                            <a className="underline" href="/roster/export.csv">
                                Export (CSV)
                            </a>
                            <a className="underline" href="/directory">
                                Directory
                            </a>
                            <a className="underline" href="/roster/mls-ids">
                                Agents' MLS IDs
                            </a>
                        </span>
                    }
                />
                <section
                    className={`grid gap-2 rounded-lg border p-4 text-sm ${settings.guard_licence ? '' : 'border-amber-300 bg-amber-50 text-amber-900'}`}
                >
                    <p className="font-medium">
                        {settings.guard_licence
                            ? "License guard is on: deals go under contract only with an active license in the deal's state" +
                              (settings.eo_required ? ' and active E&O.' : '.')
                            : "License guard is off. Turn it on once your agents' licenses are loaded, so no deal goes under contract with an expired license."}
                    </p>
                    {isOwner && (
                        <span className="flex flex-wrap gap-2">
                            <Button
                                size="sm"
                                variant={
                                    settings.guard_licence
                                        ? 'outline'
                                        : 'default'
                                }
                                onClick={() =>
                                    save({
                                        guard_licence: !settings.guard_licence,
                                    })
                                }
                            >
                                {settings.guard_licence
                                    ? 'Turn the guard off'
                                    : 'Turn the guard on'}
                            </Button>
                            <label className="flex items-center gap-1">
                                <input
                                    type="checkbox"
                                    className="size-4"
                                    checked={settings.eo_required}
                                    onChange={(e) =>
                                        save({ eo_required: e.target.checked })
                                    }
                                />{' '}
                                Require active E&O
                            </label>
                        </span>
                    )}
                </section>
                <section className="grid grid-cols-2 gap-2 sm:grid-cols-6">
                    {tiles.map(([k, label]) => (
                        <div key={k} className="rounded-lg border p-3 text-sm">
                            <p className="text-muted-foreground">{label}</p>
                            <p className="text-xl font-semibold">
                                {dashboard.counts[k] ?? 0}
                            </p>
                        </div>
                    ))}
                </section>
                <ul className="divide-y rounded-lg border text-sm">
                    {dashboard.agents.length === 0 && (
                        <li className="p-3 text-muted-foreground">
                            No active agents yet.
                        </li>
                    )}
                    {dashboard.agents.map((a) => (
                        <li
                            key={a.ulid}
                            className="flex flex-wrap items-center justify-between gap-2 p-3"
                        >
                            <Link
                                className="font-medium hover:underline"
                                href={`/roster/${a.ulid}`}
                            >
                                {a.name}
                            </Link>
                            <span className="flex flex-wrap gap-1">
                                {a.issues.length === 0 ? (
                                    <Badge variant="secondary">
                                        All current
                                    </Badge>
                                ) : (
                                    a.issues.map((i, n) => (
                                        <Badge key={n} variant={tone[i.level]}>
                                            {i.text}
                                        </Badge>
                                    ))
                                )}
                            </span>
                        </li>
                    ))}
                </ul>
                {requests.length > 0 && (
                    <section className="grid gap-1 rounded-lg border border-amber-300 p-4 text-sm">
                        <h2 className="font-semibold">
                            Updates waiting for approval
                        </h2>
                        {requests.map((r) => (
                            <p key={r.ulid}>
                                {r.agent} sent a new{' '}
                                {r.kind === 'eo'
                                    ? 'E&O'
                                    : r.kind === 'licence'
                                      ? 'license'
                                      : r.kind === 'mls'
                                        ? 'MLS membership'
                                        : 'association membership'}{' '}
                                (
                                {new Date(r.submitted_at).toLocaleDateString(
                                    'en-US',
                                )}
                                ) — open the agent to approve.
                            </p>
                        ))}
                    </section>
                )}
                {isOwner && (
                    <AgreementEditor
                        kind="agreement"
                        label="Independent contractor agreement"
                        current={agreements.agreement}
                    />
                )}
                {isOwner && (
                    <AgreementEditor
                        kind="policy"
                        label="Policy manual"
                        current={agreements.policy}
                    />
                )}
                <CeRules rules={ceRules} />
            </div>
        </>
    );
}

RosterIndex.layout = {
    breadcrumbs: [{ title: 'Roster and compliance', href: '/roster' }],
};

function AgreementEditor({
    kind,
    label,
    current,
}: {
    kind: string;
    label: string;
    current: { title: string; version: number; body: string } | null;
}) {
    const form = useForm({
        kind,
        title: current?.title ?? label,
        body: current?.body ?? '',
    });

    return (
        <details className="rounded-lg border p-4 text-sm">
            <summary className="cursor-pointer font-semibold">
                {label}{' '}
                {current ? `(version ${current.version})` : '(not set yet)'}
            </summary>
            <form
                className="mt-2 grid gap-2"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post('/roster/agreements', { preserveScroll: true });
                }}
            >
                <Input
                    aria-label={`${label} title`}
                    value={form.data.title}
                    onChange={(e) => form.setData('title', e.target.value)}
                />
                <textarea
                    aria-label={`${label} text`}
                    className="min-h-48 rounded border bg-background p-2"
                    value={form.data.body}
                    onChange={(e) => form.setData('body', e.target.value)}
                />
                <p className="text-xs text-muted-foreground">
                    Publishing creates a new version. Agents who signed an
                    earlier version are asked to sign again.
                </p>
                <Button type="submit" size="sm" className="justify-self-start">
                    Publish new version
                </Button>
                {Object.values(form.errors)[0] && (
                    <p role="alert" className="text-destructive">
                        {Object.values(form.errors)[0]}
                    </p>
                )}
            </form>
        </details>
    );
}

function CeRules({ rules }: { rules: Props['ceRules'] }) {
    const form = useForm({
        state: '',
        hours: '',
        cycle_months: '24',
        topics: [
            { topic: '', hours: '' },
            { topic: '', hours: '' },
        ],
    });

    return (
        <details className="rounded-lg border p-4 text-sm">
            <summary className="cursor-pointer font-semibold">
                Continuing education rules ({rules.length} state
                {rules.length === 1 ? '' : 's'})
            </summary>
            <p className="mt-2 text-muted-foreground">
                Set each state's requirement from the state's official rules.
                RightAlly tracks every agent against it, timed to their license
                renewal.
            </p>
            <ul className="my-2 grid gap-1">
                {rules.map((r) => (
                    <li key={r.state}>
                        {r.state}: {r.hours} hours every {r.cycle_months} months
                        {r.topics.length
                            ? ` — including ${r.topics.map((t) => `${t.hours} h ${t.topic}`).join(', ')}`
                            : ''}
                    </li>
                ))}
            </ul>
            <form
                className="flex flex-wrap items-center gap-2"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post('/roster/ce/rules', {
                        preserveScroll: true,
                        onSuccess: () => form.reset(),
                    });
                }}
            >
                <Input
                    aria-label="State"
                    placeholder="State"
                    maxLength={2}
                    className="w-20"
                    value={form.data.state}
                    onChange={(e) => form.setData('state', e.target.value)}
                />
                <Input
                    aria-label="Hours required"
                    type="number"
                    step="0.5"
                    placeholder="Hours"
                    className="w-24"
                    value={form.data.hours}
                    onChange={(e) => form.setData('hours', e.target.value)}
                />
                every{' '}
                <Input
                    aria-label="Cycle in months"
                    type="number"
                    className="w-20"
                    value={form.data.cycle_months}
                    onChange={(e) =>
                        form.setData('cycle_months', e.target.value)
                    }
                />{' '}
                months
                {form.data.topics.map((t, i) => (
                    <span key={i} className="flex gap-1">
                        <Input
                            aria-label={`Required topic ${i + 1}`}
                            placeholder="Topic (optional)"
                            className="w-36"
                            value={t.topic}
                            onChange={(e) =>
                                form.setData(
                                    'topics',
                                    form.data.topics.map((x, j) =>
                                        j === i
                                            ? { ...x, topic: e.target.value }
                                            : x,
                                    ),
                                )
                            }
                        />
                        <Input
                            aria-label={`Topic ${i + 1} hours`}
                            type="number"
                            step="0.5"
                            placeholder="h"
                            className="w-16"
                            value={t.hours}
                            onChange={(e) =>
                                form.setData(
                                    'topics',
                                    form.data.topics.map((x, j) =>
                                        j === i
                                            ? { ...x, hours: e.target.value }
                                            : x,
                                    ),
                                )
                            }
                        />
                    </span>
                ))}
                <Button type="submit" size="sm" variant="outline">
                    Save rule
                </Button>
                {Object.values(form.errors)[0] && (
                    <p role="alert" className="w-full text-destructive">
                        {Object.values(form.errors)[0]}
                    </p>
                )}
            </form>
        </details>
    );
}
