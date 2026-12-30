import { Head, router, useForm } from '@inertiajs/react';

import { SpeakButton } from '@/components/ai/speak-button';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { PageHeader } from '@/components/ui/page-header';

type Mine = {
    ulid: string;
    title: string;
    body: string;
    created_at: string;
    status: string;
    note: string | null;
    credits: number;
};
type Road = {
    ulid: string;
    title: string;
    status: string;
    votes: number;
    voted: boolean;
};

const TONE: Record<string, 'secondary' | 'default' | 'outline'> = {
    received: 'outline',
    planned: 'secondary',
    building: 'secondary',
    released: 'default',
    declined: 'outline',
};

/**
 * Owner's request (Dec 2026): anyone in a brokerage suggests an idea, typed or spoken, sees where each one stands, and
 * votes on what RightAlly is building. Ideas stay private to the brokerage; the public list is in RightAlly's words.
 */
export default function IdeasPage({
    mine,
    roadmap,
    statuses,
    credits,
}: {
    mine: Mine[];
    roadmap: Road[];
    statuses: Record<string, string>;
    credits: { first_credits: number; others_credits: number };
}) {
    const form = useForm({
        body: '',
        page:
            typeof document !== 'undefined' && document.referrer
                ? (() => {
                      try {
                          return new URL(document.referrer).pathname;
                      } catch {
                          return '';
                      }
                  })()
                : '',
        may_name: false,
    });

    return (
        <>
            <Head title="Suggest an idea" />
            <div className="mx-auto grid w-full max-w-3xl gap-8 p-4 md:p-6">
                <PageHeader
                    title="Suggest an idea"
                    description={`Tell us what would make RightAlly better for you. We read every idea and tell you when it moves. When one is released, whoever asked first gets ${credits.first_credits} AI credits, and everyone who asked for the same thing gets ${credits.others_credits}.`}
                />

                <form
                    className="grid gap-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post('/ideas', {
                            preserveScroll: true,
                            onSuccess: () => form.reset('body', 'may_name'),
                        });
                    }}
                >
                    <label htmlFor="idea" className="text-base font-medium">
                        Your idea
                    </label>
                    <textarea
                        id="idea"
                        rows={5}
                        className="w-full rounded-md border bg-background p-3 text-base"
                        placeholder="I wish RightAlly could remind my agents when a client's birthday is coming up, so they can send a card."
                        value={form.data.body}
                        onChange={(e) => form.setData('body', e.target.value)}
                    />
                    <div className="flex flex-wrap items-center gap-3">
                        <SpeakButton
                            label="Speak your idea"
                            onText={(t) =>
                                form.setData(
                                    'body',
                                    (form.data.body + ' ' + t).trim(),
                                )
                            }
                        />
                        <span className="text-sm text-muted-foreground">
                            Tip: say what it would save you, like time or missed
                            deals.
                        </span>
                    </div>
                    {form.errors.body && (
                        <p className="text-sm text-destructive">
                            {form.errors.body}
                        </p>
                    )}
                    <label className="flex items-start gap-2 text-base">
                        <input
                            type="checkbox"
                            className="mt-1 size-4"
                            checked={form.data.may_name}
                            onChange={(e) =>
                                form.setData('may_name', e.target.checked)
                            }
                        />
                        <span>
                            You can name us when it&apos;s released (in
                            What&apos;s new and RightAlly&apos;s posts).
                        </span>
                    </label>
                    <div>
                        <Button disabled={form.processing}>Send my idea</Button>
                    </div>
                </form>

                {roadmap.length > 0 && (
                    <section className="grid gap-3">
                        <h2 className="text-lg font-medium">
                            What we&apos;re building
                        </h2>
                        <p className="text-sm text-muted-foreground">
                            Want one of these too? Tap &quot;I want this&quot;
                            so we know.
                        </p>
                        <ul className="grid gap-2">
                            {roadmap.map((r) => (
                                <li
                                    key={r.ulid}
                                    className="flex flex-wrap items-center gap-3 rounded-md border p-3"
                                >
                                    <span className="flex-1 text-base">
                                        {r.title}
                                    </span>
                                    <Badge variant="secondary">
                                        {statuses[r.status]}
                                    </Badge>
                                    <Button
                                        size="sm"
                                        variant={
                                            r.voted ? 'default' : 'outline'
                                        }
                                        aria-pressed={r.voted}
                                        onClick={() =>
                                            router.post(
                                                `/ideas/${r.ulid}/vote`,
                                                {},
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        {r.voted
                                            ? 'You want this'
                                            : 'I want this'}{' '}
                                        ({r.votes})
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                <section className="grid gap-3">
                    <h2 className="text-lg font-medium">Your ideas</h2>
                    {mine.length === 0 && (
                        <p className="text-muted-foreground">
                            Your ideas appear here with where each one stands.
                        </p>
                    )}
                    <ul className="grid gap-2">
                        {mine.map((i) => (
                            <li
                                key={i.ulid}
                                className="grid gap-1 rounded-md border p-3"
                            >
                                <span className="flex flex-wrap items-center gap-2">
                                    <span className="font-medium">
                                        {i.title}
                                    </span>
                                    <Badge
                                        variant={TONE[i.status] ?? 'outline'}
                                    >
                                        {statuses[i.status] ?? i.status}
                                    </Badge>
                                    {i.credits > 0 && (
                                        <Badge>
                                            {i.credits} AI credits, thank you
                                        </Badge>
                                    )}
                                </span>
                                {i.note && (
                                    <span className="text-sm">
                                        From RightAlly: {i.note}
                                    </span>
                                )}
                                <span className="text-sm text-muted-foreground">
                                    Sent{' '}
                                    {new Date(i.created_at).toLocaleDateString(
                                        'en-US',
                                    )}
                                </span>
                            </li>
                        ))}
                    </ul>
                </section>
            </div>
        </>
    );
}
