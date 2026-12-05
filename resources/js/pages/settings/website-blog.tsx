import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';

import { confirmCredits } from '@/components/credit-consent';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { Textarea } from '@/components/ui/textarea';

type Post = {
    ulid: string;
    title: string;
    slug: string;
    category: string | null;
    author: string | null;
    state: 'draft' | 'live' | 'scheduled';
    published_at: string | null;
    score: number;
};
type AgentPost = {
    ulid: string;
    title: string;
    agent: string;
    state: 'draft' | 'review' | 'returned' | 'live' | 'scheduled';
    submitted_at: string | null;
    note: string | null;
    html: string | null;
    excerpt: string | null;
    preview_url: string | null;
};
type Props = {
    posts: Post[];
    places: { slug: string; name: string }[];
    market_updates: { enabled: boolean; places: string[] };
    agent_posts: AgentPost[];
    post_approval: boolean;
};

const stateLabel = { draft: 'Draft', live: 'Live', scheduled: 'Scheduled' };
const opts = { preserveScroll: true };

/** Settings → Website → blog: posts with their score, the AI writer and monthly market updates. */
export default function WebsiteBlog({
    posts,
    places,
    market_updates,
    agent_posts,
    post_approval,
}: Props) {
    return (
        <>
            <Head title="Blog" />
            <div className="mx-auto grid w-full max-w-4xl gap-6 p-4 md:p-6">
                <PageHeader
                    title="Blog"
                    description="Local market updates and guides bring visitors from Google and AI assistants. Each post shows its search and AI-answer score."
                />
                <div className="flex items-center gap-2">
                    <Link
                        href="/settings/website"
                        className="text-sm text-muted-foreground"
                    >
                        ← Website
                    </Link>
                    <Button asChild className="ml-auto" variant="outline">
                        <Link href="/settings/website/blog/new">New post</Link>
                    </Button>
                </div>
                <AgentPosts posts={agent_posts} approval={post_approval} />
                <AiWriter places={places} />
                {posts.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No posts yet. Start with the question buyers ask you
                        most.
                    </p>
                ) : (
                    <ul className="grid gap-2 text-sm">
                        {posts.map((p) => (
                            <li
                                key={p.ulid}
                                className="flex flex-wrap items-center gap-2 rounded-lg border p-3"
                            >
                                <Link
                                    href={`/settings/website/blog/${p.ulid}`}
                                    className="font-medium hover:underline"
                                >
                                    {p.title}
                                </Link>
                                <Badge
                                    variant={
                                        p.state === 'live'
                                            ? 'secondary'
                                            : 'outline'
                                    }
                                >
                                    {stateLabel[p.state]}
                                </Badge>
                                {p.category && (
                                    <span className="text-muted-foreground">
                                        {p.category}
                                    </span>
                                )}
                                <span className="ml-auto text-xs text-muted-foreground">
                                    {p.published_at
                                        ? new Date(
                                              p.published_at,
                                          ).toLocaleDateString()
                                        : ''}{' '}
                                    {p.author ? `· ${p.author}` : ''}
                                </span>
                                <Badge variant="outline">Score {p.score}</Badge>
                            </li>
                        ))}
                    </ul>
                )}
                <MarketUpdates places={places} settings={market_updates} />
            </div>
        </>
    );
}

const agentLabel: Record<AgentPost['state'], string> = {
    draft: 'Draft',
    review: 'Waiting for you',
    returned: 'Sent back',
    live: 'Live',
    scheduled: 'Scheduled',
};

/** Dec 2026: agents' blog posts — read, approve or send back with a note. */
function AgentPosts({
    posts,
    approval,
}: {
    posts: AgentPost[];
    approval: boolean;
}) {
    const waiting = posts.filter((p) => p.state === 'review');
    const others = posts.filter((p) => p.state !== 'review');
    if (posts.length === 0) {
        return null;
    }

    return (
        <section
            id="agent-posts"
            className="grid gap-3 rounded-lg border p-4 text-sm"
        >
            <div>
                <h2 className="font-semibold">
                    Agents' blog posts
                    {waiting.length > 0 &&
                        ` · ${waiting.length} waiting for you`}
                </h2>
                <p className="text-muted-foreground">
                    {approval
                        ? 'Posts your agents wrote for their websites. They go live only when you approve them.'
                        : 'Posts your agents published on their websites. To check posts first, turn on "I approve agent blog posts" in Website builder › Agent websites and brand kit.'}
                </p>
            </div>
            {waiting.map((p) => (
                <Waiting key={p.ulid} post={p} />
            ))}
            {others.length > 0 && (
                <ul className="grid gap-1">
                    {others.map((p) => (
                        <li
                            key={p.ulid}
                            className="flex flex-wrap items-center gap-2"
                        >
                            <span className="font-medium">{p.title}</span>
                            <span className="text-muted-foreground">
                                by {p.agent}
                            </span>
                            <Badge variant="outline">
                                {agentLabel[p.state]}
                            </Badge>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

function Waiting({ post }: { post: AgentPost }) {
    const [open, setOpen] = useState(false);
    const [note, setNote] = useState('');
    const [sendingBack, setSendingBack] = useState(false);
    const decide = (approve: boolean) =>
        router.post(
            `/settings/website/blog/agent-posts/${post.ulid}/decide`,
            { approve, note },
            { preserveScroll: true },
        );

    return (
        <article className="grid gap-2 rounded-md border bg-muted/30 p-3">
            <div className="flex flex-wrap items-center gap-2">
                <h3 className="font-medium">{post.title}</h3>
                <span className="text-muted-foreground">by {post.agent}</span>
                <Badge>Waiting for you</Badge>
            </div>
            {post.excerpt && (
                <p className="text-muted-foreground">{post.excerpt}</p>
            )}
            <div className="flex flex-wrap gap-2">
                <Button
                    size="sm"
                    variant="ghost"
                    onClick={() => setOpen(!open)}
                >
                    {open ? 'Hide the post' : 'Read the post'}
                </Button>
                {post.preview_url && (
                    <Button asChild size="sm" variant="ghost">
                        <a
                            href={post.preview_url}
                            target="_blank"
                            rel="noreferrer"
                        >
                            See it on their website
                        </a>
                    </Button>
                )}
            </div>
            {open && post.html && (
                <div
                    className="grid max-w-none gap-2 rounded-md border bg-background p-4 leading-relaxed [&_a]:underline [&_h2]:mt-2 [&_h2]:text-base [&_h2]:font-semibold [&_h3]:font-semibold [&_li]:ml-5 [&_ol]:list-decimal [&_ul]:list-disc"
                    // Markdown turned into HTML on the server with raw HTML stripped and unsafe links dropped.
                    dangerouslySetInnerHTML={{ __html: post.html }}
                />
            )}
            {sendingBack && (
                <label className="grid gap-1">
                    <span className="font-medium">
                        What should {post.agent} change?
                    </span>
                    <Textarea
                        rows={3}
                        maxLength={1000}
                        value={note}
                        onChange={(e) => setNote(e.target.value)}
                    />
                </label>
            )}
            <div className="flex flex-wrap gap-2">
                <Button size="sm" onClick={() => decide(true)}>
                    Approve and publish
                </Button>
                {sendingBack ? (
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={note.trim() === ''}
                        onClick={() => decide(false)}
                    >
                        Send back with this note
                    </Button>
                ) : (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => setSendingBack(true)}
                    >
                        Ask for a change
                    </Button>
                )}
            </div>
        </article>
    );
}

function AiWriter({ places }: { places: Props['places'] }) {
    const form = useForm({
        topic: '',
        audience: '',
        tone: 'friendly',
        length: 'medium',
        area: '',
        keywords: '',
    });

    return (
        <form
            className="grid gap-3 rounded-lg border p-4 text-sm"
            onSubmit={(e) => {
                e.preventDefault();
                void confirmCredits('ai.site_post').then(
                    (ok) => ok && form.post('/settings/website/ai/post'),
                );
            }}
        >
            <h2 className="font-semibold">Write a post with AI</h2>
            <p className="text-muted-foreground">
                AI writes a draft from your brief, using only real figures from
                your MLS data. It checks the draft for search and AI answers and
                for Fair Housing wording. Nothing is published until you choose
                to. Uses AI credits.
            </p>
            <Input
                aria-label="Topic"
                placeholder="Topic, e.g. How much are closing costs in Austin?"
                value={form.data.topic}
                onChange={(e) => form.setData('topic', e.target.value)}
            />
            <div className="grid gap-3 sm:grid-cols-2">
                <Input
                    aria-label="Readers"
                    placeholder="Readers, e.g. first-time buyers"
                    value={form.data.audience}
                    onChange={(e) => form.setData('audience', e.target.value)}
                />
                <Input
                    aria-label="Keywords"
                    placeholder="Keywords (optional)"
                    value={form.data.keywords}
                    onChange={(e) => form.setData('keywords', e.target.value)}
                />
                <select
                    aria-label="Area figures"
                    className="rounded-md border bg-background px-2 py-2"
                    value={form.data.area}
                    onChange={(e) => form.setData('area', e.target.value)}
                >
                    <option value="">No market figures</option>
                    {places.map((p) => (
                        <option key={p.slug} value={p.slug}>
                            Use figures for {p.name}
                        </option>
                    ))}
                </select>
                <div className="flex gap-2">
                    <select
                        aria-label="Tone"
                        className="flex-1 rounded-md border bg-background px-2"
                        value={form.data.tone}
                        onChange={(e) => form.setData('tone', e.target.value)}
                    >
                        <option value="friendly">Friendly</option>
                        <option value="expert">Expert</option>
                        <option value="luxury">Luxury</option>
                    </select>
                    <select
                        aria-label="Length"
                        className="flex-1 rounded-md border bg-background px-2"
                        value={form.data.length}
                        onChange={(e) => form.setData('length', e.target.value)}
                    >
                        <option value="short">Short</option>
                        <option value="medium">Medium</option>
                        <option value="long">Long</option>
                    </select>
                </div>
            </div>
            {Object.values(form.errors).map((m) => (
                <p key={m} className="text-destructive">
                    {m}
                </p>
            ))}
            <div>
                <Button
                    disabled={form.processing || form.data.topic.trim() === ''}
                >
                    {form.processing
                        ? 'Writing… (up to a minute)'
                        : 'Write draft'}
                </Button>
            </div>
        </form>
    );
}

function MarketUpdates({
    places,
    settings,
}: {
    places: Props['places'];
    settings: Props['market_updates'];
}) {
    const form = useForm({
        enabled: settings.enabled,
        places: settings.places,
    });
    const toggle = (slug: string, on: boolean) =>
        form.setData(
            'places',
            on
                ? [...form.data.places, slug].slice(0, 10)
                : form.data.places.filter((p) => p !== slug),
        );

    return (
        <form
            className="grid gap-3 rounded-lg border p-4 text-sm"
            onSubmit={(e) => {
                e.preventDefault();
                form.post('/settings/website/ai/market-updates', opts);
            }}
        >
            <h2 className="font-semibold">Monthly market updates</h2>
            <p className="text-muted-foreground">
                On the 1st of each month, AI drafts a market update for each
                area you choose from that month&apos;s MLS figures, and we email
                you to review it. Up to 10 areas. Uses AI credits.
            </p>
            <label className="flex items-center gap-2">
                <input
                    type="checkbox"
                    checked={form.data.enabled}
                    onChange={(e) => form.setData('enabled', e.target.checked)}
                />{' '}
                Draft monthly market updates
            </label>
            {places.length === 0 ? (
                <p className="text-muted-foreground">
                    Areas appear once your MLS listings are connected.
                </p>
            ) : (
                <div className="flex max-h-48 flex-wrap gap-3 overflow-y-auto">
                    {places.map((p) => (
                        <label key={p.slug} className="flex items-center gap-1">
                            <input
                                type="checkbox"
                                checked={form.data.places.includes(p.slug)}
                                onChange={(e) =>
                                    toggle(p.slug, e.target.checked)
                                }
                            />{' '}
                            {p.name}
                        </label>
                    ))}
                </div>
            )}
            {Object.values(form.errors).map((m) => (
                <p key={m} className="text-destructive">
                    {m}
                </p>
            ))}
            <div>
                <Button variant="outline" disabled={form.processing}>
                    Save
                </Button>
            </div>
        </form>
    );
}
