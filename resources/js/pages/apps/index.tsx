import { Head, Link, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { Monogram, type AppEntry } from '@/components/connect/monogram';
import { PageHeader } from '@/components/ui/page-header';

/** Apps: connect the tools you already use (specs/connect/01). */
type CrmRules = {
    agents_may_connect: boolean;
    what_syncs: string;
    choices: Record<string, string>;
} | null;

export default function Apps({
    categories,
    apps,
    crmRules = null,
}: {
    categories: Record<string, string>;
    apps: AppEntry[];
    crmRules?: CrmRules;
}) {
    const [q, setQ] = useState('');
    const [show, setShow] = useState<'all' | 'connected' | 'available'>('all');
    const list = useMemo(
        () =>
            apps.filter(
                (a) =>
                    (q === '' ||
                        `${a.name} ${a.summary} ${a.category_name}`
                            .toLowerCase()
                            .includes(q.toLowerCase())) &&
                    (show === 'all' ||
                        (show === 'connected' &&
                            (a.connected > 0 || a.problem)) ||
                        (show === 'available' && a.status === 'available')),
            ),
        [apps, q, show],
    );

    return (
        <>
            <Head title="Apps" />
            <div className="grid gap-6 p-4">
                <PageHeader
                    title="Apps"
                    description="Connect the tools you already use and bring their data into RightAlly. Connecting is free; you only pay a vendor for what you buy from them."
                />
                <div className="flex flex-wrap items-center gap-2">
                    <Input
                        className="max-w-xs"
                        placeholder="Search apps"
                        aria-label="Search apps"
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                    />
                    {(['all', 'connected', 'available'] as const).map((s) => (
                        <button
                            key={s}
                            type="button"
                            onClick={() => setShow(s)}
                            className={`h-9 rounded-md border px-3 text-sm ${show === s ? 'bg-primary text-primary-foreground' : 'bg-background'}`}
                        >
                            {s === 'all'
                                ? 'All'
                                : s === 'connected'
                                  ? 'Connected'
                                  : 'Ready to connect'}
                        </button>
                    ))}
                </div>

                {crmRules && <AgentCrmRules rules={crmRules} />}

                {Object.entries(categories).map(([key, title]) => {
                    const inCategory = list.filter((a) => a.category === key);
                    if (inCategory.length === 0) return null;

                    return (
                        <section key={key} className="grid gap-3">
                            <h2 className="text-sm font-semibold">{title}</h2>
                            <ul className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                                {inCategory.map((a) => (
                                    <li key={a.key}>
                                        <Link
                                            href={`/apps/${a.key}`}
                                            className="flex h-full gap-3 rounded-lg border p-4 text-sm hover:bg-muted/40"
                                        >
                                            <Monogram name={a.name} />
                                            <span className="grid gap-1">
                                                <span className="flex flex-wrap items-center gap-2 font-medium">
                                                    {a.name}
                                                    {a.connected > 0 &&
                                                        !a.problem && (
                                                            <Badge>
                                                                Connected
                                                            </Badge>
                                                        )}
                                                    {a.problem && (
                                                        <Badge variant="destructive">
                                                            Needs attention
                                                        </Badge>
                                                    )}
                                                    {a.status === 'soon' && (
                                                        <Badge variant="outline">
                                                            Coming soon
                                                        </Badge>
                                                    )}
                                                </span>
                                                <span className="text-muted-foreground">
                                                    {a.summary}
                                                </span>
                                            </span>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    );
                })}
                {list.length === 0 &&
                    (show === 'connected' && q === '' ? (
                        <p className="text-sm text-muted-foreground">
                            Nothing is connected yet. Open an app and press
                            Connect; it shows here once it is connected.
                        </p>
                    ) : (
                        <p className="text-sm text-muted-foreground">
                            No apps match. Ask us for the one you need from any
                            app's page, or use webhooks and Zapier in the
                            meantime.
                        </p>
                    ))}
            </div>
        </>
    );
}

Apps.layout = {
    breadcrumbs: [{ title: 'Apps', href: '/apps' }],
};

/** Owner's request (Dec 2026): whether agents may link their own CRM, and which of their clients come over. */
function AgentCrmRules({ rules }: { rules: NonNullable<CrmRules> }) {
    const save = (data: { agents_may_connect: boolean; what_syncs: string }) =>
        router.post('/settings/crm-sync', data, { preserveScroll: true });

    return (
        <section className="grid gap-3 rounded-lg border p-4 text-base">
            <h2 className="text-lg font-semibold">Your agents' own CRMs</h2>
            <p className="text-muted-foreground">
                Many agents already use Follow Up Boss, BoldTrail, GoHighLevel
                or another CRM. Choose whether they can link it, and which of
                their clients come into RightAlly. Clients already here stay.
            </p>
            <label className="flex items-center gap-2">
                <input
                    type="checkbox"
                    className="size-5"
                    checked={rules.agents_may_connect}
                    onChange={(e) =>
                        save({
                            agents_may_connect: e.target.checked,
                            what_syncs: rules.what_syncs,
                        })
                    }
                />
                Agents may link their own CRM
            </label>
            <fieldset
                className="grid gap-2"
                disabled={!rules.agents_may_connect}
            >
                <legend className="mb-1 font-medium">What comes over</legend>
                {Object.entries(rules.choices).map(([key, label]) => (
                    <label key={key} className="flex items-center gap-2">
                        <input
                            type="radio"
                            name="what_syncs"
                            className="size-5"
                            checked={rules.what_syncs === key}
                            onChange={() =>
                                save({
                                    agents_may_connect:
                                        rules.agents_may_connect,
                                    what_syncs: key,
                                })
                            }
                        />
                        {label}
                        {key === 'under_contract' && (
                            <span className="text-sm text-muted-foreground">
                                (recommended: what you need for compliance and
                                commission; the agent's other contacts stay
                                theirs)
                            </span>
                        )}
                    </label>
                ))}
            </fieldset>
        </section>
    );
}
