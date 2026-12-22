import { Head, router } from '@inertiajs/react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';

type Chat = {
    ulid: string;
    page: string;
    outcome: string;
    at: string;
    messages: { role: 'visitor' | 'ailly' | 'agent'; body: string }[];
};

const OUTCOMES: Record<string, string> = {
    lead: 'Left their details',
    call: 'Asked for a call',
    showing: 'Asked for a showing',
};

const WHO: Record<string, string> = {
    visitor: 'Visitor',
    ailly: 'Assistant',
    agent: 'Agent',
};

/**
 * QA 22 Dec (Lakshmi B146): Assistant history. The chats your website assistant had this month, each with the
 * visitor's questions and the answers, newest first. The download is a separate button.
 */
export default function AillyHistory({
    month,
    chats,
}: {
    month: string;
    chats: Chat[];
}) {
    return (
        <>
            <Head title="Assistant history" />
            <div className="mx-auto grid w-full max-w-4xl gap-6 p-4 md:p-6">
                <PageHeader
                    title="Assistant history"
                    description="The chats your website assistant had, with what each visitor asked and what it answered."
                />
                <div className="flex flex-wrap items-end gap-3">
                    <label className="grid gap-1 text-sm">
                        Month
                        <Input
                            type="month"
                            value={month}
                            onChange={(e) =>
                                e.target.value &&
                                router.get(
                                    '/settings/ailly/history',
                                    { month: e.target.value },
                                    { preserveScroll: true },
                                )
                            }
                        />
                    </label>
                    <Button asChild variant="outline">
                        <a
                            href={`/settings/ailly/audit?month=${encodeURIComponent(month)}`}
                            download
                        >
                            Download this month (spreadsheet)
                        </a>
                    </Button>
                </div>
                {chats.length === 0 ? (
                    <p className="rounded-lg border p-4 text-muted-foreground">
                        No chats this month.
                    </p>
                ) : (
                    <ul className="grid gap-4">
                        {chats.map((c) => (
                            <li
                                key={c.ulid}
                                className="grid gap-3 rounded-lg border p-4"
                            >
                                <div className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                                    <span>
                                        {new Date(c.at).toLocaleString(
                                            undefined,
                                            {
                                                dateStyle: 'medium',
                                                timeStyle: 'short',
                                            },
                                        )}
                                    </span>
                                    {c.page && <span>on {c.page}</span>}
                                    {OUTCOMES[c.outcome] && (
                                        <Badge>{OUTCOMES[c.outcome]}</Badge>
                                    )}
                                </div>
                                <ol className="grid gap-2">
                                    {c.messages.map((m, i) => (
                                        <li
                                            key={i}
                                            className={
                                                m.role === 'visitor'
                                                    ? 'justify-self-start rounded-lg bg-muted px-3 py-2'
                                                    : 'justify-self-end rounded-lg border px-3 py-2'
                                            }
                                        >
                                            <span className="block text-xs font-semibold text-muted-foreground">
                                                {WHO[m.role] ?? m.role}
                                            </span>
                                            <span className="whitespace-pre-wrap">
                                                {m.body}
                                            </span>
                                        </li>
                                    ))}
                                </ol>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}
