import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';

type From = {
    ulid: string;
    who: string;
    body: string;
    page: string | null;
    may_name: boolean;
    at: string;
};
type Idea = {
    ulid: string;
    title: string;
    body: string;
    status: string;
    public_title: string | null;
    hq_note: string | null;
    asks: number;
    brokerages: number;
    votes: number;
    from: From[];
    created_at: string;
};

/**
 * Owner's request (Dec 2026): HQ › Ideas. Most-asked first; group the same idea from different people, set where it
 * stands (everyone who asked is told), and on Released they are thanked with AI credits. Export for the team.
 */
export default function HqIdeas({
    ideas,
    statuses,
    status,
    settings,
}: {
    ideas: Idea[];
    statuses: Record<string, string>;
    status: string;
    settings: { first_credits: number; others_credits: number };
}) {
    const rewards = useForm(settings);

    return (
        <>
            <Head title="Ideas" />
            <div className="mx-auto grid w-full max-w-5xl gap-6 p-4 md:p-6">
                <PageHeader
                    title="Ideas"
                    description="Ideas from brokers, staff and agents, most asked first. Changing a status tells everyone who asked. Releasing one adds AI credits to their accounts."
                />
                <div className="flex flex-wrap items-center gap-2">
                    <select
                        aria-label="Status"
                        className="h-9 rounded-md border bg-background px-2"
                        value={status}
                        onChange={(e) =>
                            router.get(
                                '/hq/ideas',
                                { status: e.target.value },
                                { preserveScroll: true },
                            )
                        }
                    >
                        <option value="">Any status</option>
                        {Object.entries(statuses).map(([k, v]) => (
                            <option key={k} value={k}>
                                {v}
                            </option>
                        ))}
                    </select>
                    <Button variant="outline" asChild>
                        <a href="/hq/ideas/export.csv">Export</a>
                    </Button>
                    <form
                        className="ml-auto flex flex-wrap items-center gap-2 text-sm"
                        onSubmit={(e) => {
                            e.preventDefault();
                            rewards.post('/hq/ideas/settings', {
                                preserveScroll: true,
                            });
                        }}
                    >
                        <label htmlFor="first">First to ask</label>
                        <Input
                            id="first"
                            type="number"
                            min={0}
                            className="w-24"
                            value={rewards.data.first_credits}
                            onChange={(e) =>
                                rewards.setData(
                                    'first_credits',
                                    Number(e.target.value),
                                )
                            }
                        />
                        <label htmlFor="others">Others</label>
                        <Input
                            id="others"
                            type="number"
                            min={0}
                            className="w-24"
                            value={rewards.data.others_credits}
                            onChange={(e) =>
                                rewards.setData(
                                    'others_credits',
                                    Number(e.target.value),
                                )
                            }
                        />
                        <span>AI credits</span>
                        <Button size="sm" variant="outline">
                            Save
                        </Button>
                    </form>
                </div>
                {ideas.length === 0 && (
                    <p className="text-muted-foreground">No ideas here yet.</p>
                )}
                <ul className="grid gap-3">
                    {ideas.map((i) => (
                        <IdeaRow
                            key={i.ulid}
                            idea={i}
                            statuses={statuses}
                            others={ideas.filter((o) => o.ulid !== i.ulid)}
                        />
                    ))}
                </ul>
            </div>
        </>
    );
}

function IdeaRow({
    idea,
    statuses,
    others,
}: {
    idea: Idea;
    statuses: Record<string, string>;
    others: Idea[];
}) {
    const [open, setOpen] = useState(false);
    const form = useForm({
        status: idea.status,
        public_title: idea.public_title ?? '',
        hq_note: idea.hq_note ?? '',
    });
    const [into, setInto] = useState('');

    return (
        <li className="grid gap-2 rounded-md border p-3">
            <button
                type="button"
                className="flex flex-wrap items-center gap-2 text-left"
                onClick={() => setOpen(!open)}
                aria-expanded={open}
            >
                <span className="font-medium">{idea.title}</span>
                <Badge variant="secondary">{statuses[idea.status]}</Badge>
                <span className="text-sm text-muted-foreground">
                    {idea.asks} ask{idea.asks === 1 ? '' : 's'} ·{' '}
                    {idea.brokerages} brokerage
                    {idea.brokerages === 1 ? '' : 's'} · {idea.votes} vote
                    {idea.votes === 1 ? '' : 's'}
                </span>
            </button>
            {open && (
                <div className="grid gap-3">
                    <ul className="grid gap-2 text-sm">
                        {idea.from.map((f) => (
                            <li
                                key={f.ulid}
                                className="rounded-md bg-muted/50 p-2"
                            >
                                <strong>{f.who}</strong>
                                {f.may_name ? ' · may be named' : ''}
                                {f.page ? ` · from ${f.page}` : ''}
                                <span className="block whitespace-pre-line">
                                    {f.body}
                                </span>
                            </li>
                        ))}
                    </ul>
                    <form
                        className="grid gap-2 sm:grid-cols-[10rem_1fr]"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post(`/hq/ideas/${idea.ulid}`, {
                                preserveScroll: true,
                            });
                        }}
                    >
                        <label htmlFor={`s-${idea.ulid}`}>Status</label>
                        <select
                            id={`s-${idea.ulid}`}
                            className="h-9 rounded-md border bg-background px-2"
                            value={form.data.status}
                            onChange={(e) =>
                                form.setData('status', e.target.value)
                            }
                        >
                            {Object.entries(statuses).map(([k, v]) => (
                                <option key={k} value={k}>
                                    {v}
                                </option>
                            ))}
                        </select>
                        <label htmlFor={`t-${idea.ulid}`}>Public title</label>
                        <Input
                            id={`t-${idea.ulid}`}
                            placeholder="Birthday reminders for clients"
                            value={form.data.public_title}
                            onChange={(e) =>
                                form.setData('public_title', e.target.value)
                            }
                        />
                        <label htmlFor={`n-${idea.ulid}`}>Note to them</label>
                        <Input
                            id={`n-${idea.ulid}`}
                            placeholder="Optional"
                            value={form.data.hq_note}
                            onChange={(e) =>
                                form.setData('hq_note', e.target.value)
                            }
                        />
                        <span />
                        <div className="grid gap-1">
                            {form.errors.public_title && (
                                <p className="text-sm text-destructive">
                                    {form.errors.public_title}
                                </p>
                            )}
                            <Button
                                className="w-fit"
                                disabled={form.processing}
                            >
                                Save and tell them
                            </Button>
                        </div>
                    </form>
                    {others.length > 0 && (
                        <div className="flex flex-wrap items-center gap-2 text-sm">
                            <label htmlFor={`g-${idea.ulid}`}>Same as</label>
                            <select
                                id={`g-${idea.ulid}`}
                                className="h-9 max-w-md rounded-md border bg-background px-2"
                                value={into}
                                onChange={(e) => setInto(e.target.value)}
                            >
                                <option value="">Choose an idea</option>
                                {others.map((o) => (
                                    <option key={o.ulid} value={o.ulid}>
                                        {o.title}
                                    </option>
                                ))}
                            </select>
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={into === ''}
                                onClick={() =>
                                    router.post(
                                        `/hq/ideas/${idea.ulid}/group`,
                                        { into },
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Group them
                            </Button>
                        </div>
                    )}
                </div>
            )}
        </li>
    );
}
