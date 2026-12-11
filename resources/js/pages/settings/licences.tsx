import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';

import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';

type Licence = {
    id: number;
    state: string;
    number: string;
    holder: string | null;
    status: string;
    expires_on: string | null;
    checked_at: string | null;
    hq_checked: boolean;
    good: boolean;
};

/** What each result from the state's records means, in plain words. */
const STATUS: Record<string, { label: string; note: string }> = {
    active: {
        label: 'Active',
        note: 'Confirmed in the state records. MLS boards in this state can be added.',
    },
    test: {
        label: 'Test license',
        note: 'Accepted while payments are in test mode.',
    },
    unchecked: {
        label: 'Being checked',
        note: 'This state has no public records here yet; RightAlly checks it with the state.',
    },
    new: {
        label: 'New: being checked',
        note: 'Not in the state records yet. RightAlly checks it with the state; no MLS boards in this state until it shows as active.',
    },
    expired: {
        label: 'Expired',
        note: 'Renew it with the state to add MLS boards in this state.',
    },
    inactive: {
        label: 'Inactive',
        note: 'The state shows it as inactive. Make it active to add MLS boards in this state.',
    },
    suspended: {
        label: 'Suspended',
        note: 'The state shows it as suspended. Contact the state, or us if this is wrong.',
    },
    not_found: {
        label: 'Not found',
        note: 'The state records no longer show this number. Check it, or contact us.',
    },
};

/** LV2: Settings › Licences (owners): the brokerage's licences and what the state's records say about each. */
export default function Licences({
    licences,
    states,
    mayPublish,
    siteMode,
}: {
    licences: Licence[];
    states: Record<string, string>;
    mayPublish: boolean;
    siteMode: 'full' | 'landing' | 'closed';
}) {
    const form = useForm({
        state: Object.keys(states)[0] ?? '',
        number: '',
        new: false,
    });
    // Owner's request (11 Dec 2026): before adding, show whose license it is and how many agents are under it.
    const [preview, setPreview] = useState<{
        name: string | null;
        agents: number;
    } | null>(null);
    const [checking, setChecking] = useState(false);
    const add = () =>
        form.post('/settings/licences', {
            preserveScroll: true,
            onSuccess: () => {
                form.reset('number', 'new');
                setPreview(null);
            },
        });
    const checkThenAdd = async () => {
        if (form.data.new || form.data.number.trim() === '') {
            add();

            return;
        }
        setChecking(true);
        try {
            const r = await fetch(
                '/settings/licences/check?' +
                    new URLSearchParams({
                        state: form.data.state,
                        number: form.data.number,
                    }).toString(),
                { headers: { Accept: 'application/json' } },
            );
            const j = r.ok
                ? ((await r.json()) as {
                      block: string | null;
                      name: string | null;
                      agents: number | null;
                  })
                : null;
            if (j?.block) {
                form.setError('number', j.block);
            } else if (j && (j.agents ?? 0) > 0) {
                setPreview({ name: j.name, agents: j.agents ?? 0 });
            } else {
                add();
            }
        } catch {
            add();
        } finally {
            setChecking(false);
        }
    };

    return (
        <>
            <Head title="Licenses" />
            <div className="grid max-w-3xl gap-6 p-4 text-base">
                <PageHeader
                    title="Licenses"
                    description="Your brokerage's real estate licenses. We check each one in the state's public records every day and email you 60, 30 and 7 days before one expires. MLS boards can be added in states where a license is active."
                />
                {!mayPublish && (
                    <p className="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
                        None of your licenses is active, so your website shows a
                        &quot;coming soon&quot; page. It can go live as soon as
                        one is.
                    </p>
                )}
                {siteMode === 'landing' && (
                    <p className="rounded-md border border-sky-300 bg-sky-50 p-3 text-sm text-sky-950 dark:border-sky-800 dark:bg-sky-950 dark:text-sky-100">
                        We are checking your license with the state. Meanwhile
                        your website shows as a landing page about your
                        brokerage, without listings.
                    </p>
                )}
                <section className="grid gap-3">
                    {licences.length === 0 && (
                        <p className="text-muted-foreground">
                            No licenses yet. Add yours below.
                        </p>
                    )}
                    {licences.map((l) => {
                        const s = STATUS[l.status] ?? {
                            label: l.status,
                            note: '',
                        };

                        return (
                            <div
                                key={l.id}
                                className="flex flex-wrap items-start justify-between gap-3 rounded-lg border p-4"
                            >
                                <div className="grid gap-1">
                                    <p className="font-medium">
                                        {states[l.state] ?? l.state} license{' '}
                                        {l.number}{' '}
                                        <Badge
                                            variant={
                                                l.good
                                                    ? 'secondary'
                                                    : 'destructive'
                                            }
                                        >
                                            {l.hq_checked && l.good
                                                ? 'Checked by RightAlly'
                                                : s.label}
                                        </Badge>
                                    </p>
                                    <p className="text-sm text-muted-foreground">
                                        {s.note}
                                        {l.expires_on
                                            ? ` Expires ${l.expires_on}.`
                                            : ''}
                                    </p>
                                </div>
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() =>
                                        router.post(
                                            `/settings/licences/${l.id}/remove`,
                                            {},
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    Remove
                                </Button>
                            </div>
                        );
                    })}
                </section>
                <form
                    className="grid gap-3 rounded-lg border p-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        void checkThenAdd();
                    }}
                >
                    <h2 className="font-medium">Add a license</h2>
                    <div className="flex flex-wrap items-end gap-3">
                        <label className="grid gap-1 text-sm">
                            State
                            <select
                                className="h-9 rounded-md border bg-background px-2"
                                value={form.data.state}
                                onChange={(e) =>
                                    form.setData('state', e.target.value)
                                }
                            >
                                {Object.entries(states).map(([code, name]) => (
                                    <option key={code} value={code}>
                                        {name}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="grid gap-1 text-sm">
                            License number
                            <Input
                                className="w-56"
                                autoComplete="off"
                                value={form.data.number}
                                onChange={(e) =>
                                    form.setData('number', e.target.value)
                                }
                            />
                        </label>
                        <Button
                            type="submit"
                            disabled={form.processing || checking}
                        >
                            Check and add
                        </Button>
                    </div>
                    <label className="flex items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            checked={form.data.new}
                            onChange={(e) =>
                                form.setData('new', e.target.checked)
                            }
                        />
                        My license is new (issued in the last few days)
                    </label>
                    {(form.errors.number || form.errors.state) && (
                        <p className="text-sm text-destructive" role="alert">
                            {form.errors.number ?? form.errors.state}
                        </p>
                    )}
                </form>
            </div>
            <Dialog
                open={preview !== null}
                onOpenChange={(o) => (o ? undefined : setPreview(null))}
            >
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>
                            {preview?.name ?? 'This license'}: {preview?.agents}{' '}
                            agents
                        </DialogTitle>
                        <DialogDescription className="text-base">
                            The state&apos;s records list {preview?.agents}{' '}
                            active agents licensed under{' '}
                            {preview?.name ?? 'this license'}. When you add it,
                            each one gets a page on your website under Our
                            agents, and they can join you on RightAlly from
                            there. You can turn these pages off under Website ›
                            Agents.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter className="gap-2">
                        <Button
                            variant="outline"
                            onClick={() => setPreview(null)}
                        >
                            Cancel
                        </Button>
                        <Button onClick={add} disabled={form.processing}>
                            Add the license
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

Licences.layout = {
    breadcrumbs: [{ title: 'Licenses', href: '/settings/licences' }],
};
