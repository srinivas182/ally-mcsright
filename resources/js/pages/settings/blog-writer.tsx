import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { PageHeader } from '@/components/ui/page-header';
import { AutoPublishCard } from '@/components/auto-publish-card';
import { MediaPicker, type MediaItem } from '@/components/sites/media-picker';
import { SharePlaces, type Place } from '@/components/share-places';
import {
    SchedulePicker,
    TopicPicker,
    type Plan,
    type TopicGroup,
} from '@/components/writer-plan';

type Desk = {
    id: number;
    agent: number | null;
    author: string | null;
    state: string;
    mode: string;
    level: number;
    allowance: { week: number; day: number };
    paused: string | null;
    auto: { on: boolean; blocked: string | null; since: string | null };
    cities: string;
    ideas: string;
    words: string;
    share: string[];
    topics: string[];
    kinds: string;
    schedule: Plan;
};
type Draft = {
    ulid: string;
    city: string;
    status: string;
    title: string;
    description: string;
    body: string;
    note: string | null;
    faq: { q: string; a: string }[];
    facts: { fact: string; source: string }[];
    kind: string;
    photo: string | null;
    cover: string | null;
    share_text: string;
    share_to: string[];
};
type Props = {
    included: boolean;
    manager: boolean;
    owner: boolean;
    autoTerms: string;
    hasSite: boolean;
    defaults: { state: string; cities: string };
    states: Record<string, string>;
    agents: { id: number; name: string }[];
    desks: Desk[];
    drafts: Draft[];
    published: { title: string; published_url: string }[];
    places: Place[];
    topicGroups: TopicGroup[];
    media: MediaItem[];
    plan: {
        coming: { day: string; who: string }[];
        waiting: number;
        out: number;
    };
};

const LEVELS = ['', 'Starting: 3 posts a week', 'Trusted: up to 1 a day'];
const opts = { preserveScroll: true };
const field = 'rounded-md border bg-background p-2 text-base';

/**
 * Settings → AI blog writer (MK4): local posts under your name, each one unique and approved by a person. Starts at
 * 3 a week and unlocks up to 1 a day only when Google indexes the posts.
 */
export default function BlogWriter(props: Props) {
    const { included, manager, hasSite, desks, drafts, published, plan } =
        props;
    const [media, setMedia] = useState<MediaItem[]>(props.media);
    const review = drafts.filter((d) => d.status === 'review');
    const skipped = drafts.filter((d) => d.status === 'skipped');

    return (
        <>
            <Head title="AI blog writer" />
            <div className="mx-auto grid w-full max-w-4xl gap-6 p-4 md:p-6">
                <PageHeader
                    title="AI blog writer"
                    description="Local articles for home buyers and sellers, written for your website under your name. You approve every post. Each one uses your own words or your area's market figures, so it is never the same as anyone else's."
                />
                {!included && (
                    <div className="rounded-lg border-2 border-primary/40 p-4 text-lg">
                        The AI blog writer is an extra.{' '}
                        {manager ? (
                            <Link
                                href="/settings/billing"
                                className="text-primary underline"
                            >
                                Add it under Billing → Extras
                            </Link>
                        ) : (
                            'Ask your broker to add it.'
                        )}
                    </div>
                )}
                {included && manager && !hasSite && (
                    <p className="text-lg">
                        First{' '}
                        <Link href="/settings/website" className="underline">
                            set up your website
                        </Link>
                        : posts appear on its blog.
                    </p>
                )}
                {included && desks.length > 0 && (
                    <section
                        aria-labelledby="plan-title"
                        className="grid gap-3 rounded-lg border p-4 sm:grid-cols-3"
                    >
                        <h2 id="plan-title" className="sr-only">
                            Content plan
                        </h2>
                        <div>
                            <p className="text-sm text-muted-foreground">
                                Coming this week
                            </p>
                            {plan.coming.length === 0 ? (
                                <p>
                                    Nothing planned. Switch a writer on below.
                                </p>
                            ) : (
                                <ul className="grid gap-0.5">
                                    {plan.coming.map((c, i) => (
                                        <li key={i}>
                                            {c.day}
                                            {desks.length > 1 && (
                                                <span className="text-muted-foreground">
                                                    {' '}
                                                    ({c.who})
                                                </span>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                        <div>
                            <p className="text-sm text-muted-foreground">
                                Waiting for you
                            </p>
                            <p className="text-3xl font-semibold">
                                {plan.waiting}
                            </p>
                        </div>
                        <div>
                            <p className="text-sm text-muted-foreground">
                                Went out in the last 7 days
                            </p>
                            <p className="text-3xl font-semibold">{plan.out}</p>
                        </div>
                    </section>
                )}

                <section className="grid gap-3">
                    <h2 className="text-lg font-medium">
                        Waiting for approval ({review.length})
                    </h2>
                    {review.length === 0 && (
                        <p className="text-muted-foreground">
                            Nothing waiting. New posts arrive overnight.
                        </p>
                    )}
                    {review.map((d) => (
                        <DraftCard
                            key={d.ulid}
                            draft={d}
                            manager={manager}
                            media={media}
                            onUploaded={(m) => setMedia([m, ...media])}
                        />
                    ))}
                </section>

                {included && (
                    <>
                        {desks.map((d) => (
                            <div key={d.id} className="grid gap-3">
                                <DeskForm desk={d} {...props} />
                                {manager && (
                                    <AutoPublishCard
                                        url={`/settings/blog-writer/desks/${d.id}/auto`}
                                        auto={d.auto}
                                        canChange={props.owner}
                                        terms={props.autoTerms}
                                        who="the brokerage owner"
                                    />
                                )}
                            </div>
                        ))}
                        {manager && (
                            <DeskForm
                                desk={null}
                                {...props}
                                first={desks.length === 0}
                            />
                        )}
                    </>
                )}

                {skipped.length > 0 && (
                    <section className="grid gap-1">
                        <h2 className="text-lg font-medium">
                            Days skipped, and why
                        </h2>
                        {skipped.map((d) => (
                            <p key={d.ulid} className="text-muted-foreground">
                                {d.note}
                            </p>
                        ))}
                    </section>
                )}

                {published.length > 0 && (
                    <section className="grid gap-1">
                        <h2 className="text-lg font-medium">Published</h2>
                        {published.map((p) => (
                            <a
                                key={p.published_url}
                                className="underline"
                                href={p.published_url}
                                target="_blank"
                                rel="noopener"
                            >
                                {p.title}
                            </a>
                        ))}
                    </section>
                )}
            </div>
        </>
    );
}

function DeskForm({
    desk,
    manager,
    defaults,
    states,
    agents,
    places,
    topicGroups,
    first = false,
}: Props & { desk: Desk | null; first?: boolean }) {
    const [open, setOpen] = useState(desk !== null || first);
    const [form, setForm] = useState({
        mode: desk?.mode ?? 'test',
        state: desk?.state ?? defaults.state,
        cities: desk?.cities ?? defaults.cities,
        ideas: desk?.ideas ?? '',
        words: desk?.words ?? '',
        agent: desk?.agent ?? (null as number | null),
        share: desk?.share ?? ([] as string[]),
        topics: desk?.topics ?? ([] as string[]),
        kinds: desk?.kinds ?? 'posts',
        schedule:
            desk?.schedule ??
            ({ every: 'default', days: [], date: '1', time: '' } as Plan),
    });
    const set = (
        k: keyof typeof form,
        v: string | number | null | string[] | Plan,
    ) => setForm({ ...form, [k]: v });

    if (!open) {
        return (
            <Button variant="outline" onClick={() => setOpen(true)}>
                Add a blog writer for one of your agents
            </Button>
        );
    }

    return (
        <form
            className="grid gap-3 rounded-lg border p-4"
            onSubmit={(e) => {
                e.preventDefault();
                router.post('/settings/blog-writer', form, opts);
            }}
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-lg font-medium">
                    {desk === null
                        ? first
                            ? 'Your blog writer'
                            : 'A blog writer for an agent'
                        : desk.author
                          ? `Posts by ${desk.author}`
                          : 'Posts under the brokerage name'}
                </h2>
                {desk && (
                    <span className="flex gap-2">
                        <Badge variant="secondary">
                            {LEVELS[desk.level] ?? LEVELS[2]}
                        </Badge>
                        {desk.paused && (
                            <Badge variant="destructive">
                                Paused: {desk.paused}
                            </Badge>
                        )}
                    </span>
                )}
            </div>
            {manager && (
                <div className="grid gap-3 sm:grid-cols-3">
                    <label className="grid gap-1">
                        Status
                        <select
                            className={field}
                            value={form.mode}
                            onChange={(e) => set('mode', e.target.value)}
                        >
                            <option value="off">Off</option>
                            <option value="test">
                                Practice (approved posts stay drafts)
                            </option>
                            <option value="live">On</option>
                        </select>
                    </label>
                    <label className="grid gap-1">
                        State
                        <select
                            className={field}
                            value={form.state}
                            onChange={(e) => set('state', e.target.value)}
                        >
                            <option value="">Choose…</option>
                            {Object.entries(states).map(([k, v]) => (
                                <option key={k} value={k}>
                                    {v}
                                </option>
                            ))}
                        </select>
                    </label>
                    {desk === null && !first ? (
                        <label className="grid gap-1">
                            Agent
                            <select
                                className={field}
                                value={form.agent ?? ''}
                                onChange={(e) =>
                                    set(
                                        'agent',
                                        e.target.value === ''
                                            ? null
                                            : Number(e.target.value),
                                    )
                                }
                            >
                                <option value="">Choose…</option>
                                {agents.map((a) => (
                                    <option key={a.id} value={a.id}>
                                        {a.name}
                                    </option>
                                ))}
                            </select>
                        </label>
                    ) : (
                        <span />
                    )}
                    <label className="grid gap-1 sm:col-span-3">
                        Towns and cities you work in (comma between each)
                        <input
                            className={field}
                            value={form.cities}
                            onChange={(e) => set('cities', e.target.value)}
                        />
                    </label>
                </div>
            )}
            <label className="grid gap-1">
                Ideas for posts (one per line; each is used once)
                <textarea
                    className={field}
                    rows={4}
                    placeholder="What sellers on the east side ask me most"
                    value={form.ideas}
                    onChange={(e) => set('ideas', e.target.value)}
                />
            </label>
            <label className="grid gap-1">
                In your own words: what you know about your area that others
                don't (tap the microphone on your phone's keyboard to speak it)
                <textarea
                    className={field}
                    rows={5}
                    value={form.words}
                    onChange={(e) => set('words', e.target.value)}
                />
            </label>
            {manager && (
                <label className="grid gap-1">
                    What to write
                    <select
                        className={field}
                        value={form.kinds}
                        onChange={(e) => set('kinds', e.target.value)}
                    >
                        <option value="posts">Blog posts</option>
                        <option value="community">
                            Community pages (your words on each area page)
                        </option>
                        <option value="both">Both, taking turns</option>
                    </select>
                </label>
            )}
            {manager && (
                <SchedulePicker
                    value={form.schedule}
                    onChange={(next) => set('schedule', next)}
                />
            )}
            {manager && (
                <TopicPicker
                    groups={topicGroups}
                    value={form.topics}
                    onChange={(next) => set('topics', next)}
                />
            )}
            {manager && (
                <SharePlaces
                    places={places}
                    value={form.share}
                    onChange={(next) => set('share', next)}
                />
            )}
            <Button type="submit" size="lg" className="justify-self-start">
                Save
            </Button>
        </form>
    );
}

/**
 * One approval card (Dec 2026): the title and text, the photo and the social media wording, all seen and changed
 * before approving. Approving publishes the post and shares it with that photo and those words.
 */
function DraftCard({
    draft: d,
    manager,
    media,
    onUploaded,
}: {
    draft: Draft;
    manager: boolean;
    media: MediaItem[];
    onUploaded: (m: MediaItem) => void;
}) {
    const [open, setOpen] = useState(false);
    const [e, setE] = useState<Partial<Draft>>({});
    const [choosing, setChoosing] = useState(false);
    const words = e.share_text ?? d.share_text;
    const changePhoto = (data: { another: boolean } | { media: string }) =>
        router.post(`/settings/blog-writer/drafts/${d.ulid}/cover`, data, {
            ...opts,
            onSuccess: () => setChoosing(false),
        });

    return (
        <article className="grid gap-3 rounded-lg border p-4">
            <div className="grid gap-3 sm:grid-cols-[14rem_minmax(0,1fr)]">
                {d.kind === 'post' && (
                    <figure className="grid content-start gap-1">
                        {d.photo ? (
                            <img
                                src={d.photo}
                                alt=""
                                className="aspect-[16/10] w-full rounded-md object-cover"
                            />
                        ) : (
                            <div className="grid aspect-[16/10] place-items-center rounded-md bg-muted p-3 text-center text-sm text-muted-foreground">
                                No photo yet. A cover in your website&apos;s
                                colours is made if you don&apos;t choose one.
                            </div>
                        )}
                        {manager && (
                            <div className="flex flex-wrap gap-1">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        changePhoto({ another: true })
                                    }
                                >
                                    Another photo
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    onClick={() => setChoosing(!choosing)}
                                >
                                    My photos
                                </Button>
                            </div>
                        )}
                    </figure>
                )}
                <div className="grid content-start gap-1">
                    <h3 className="text-lg font-medium">
                        {e.title ?? d.title}
                    </h3>
                    <p className="text-muted-foreground">{d.description}</p>
                    <Button
                        variant="ghost"
                        className="justify-self-start"
                        onClick={() => setOpen(!open)}
                    >
                        {open ? 'Hide the text' : 'Read and edit the text'}
                    </Button>
                </div>
            </div>
            {choosing && manager && (
                <MediaPicker
                    label="Choose one of your photos"
                    value={d.cover}
                    media={media}
                    onChange={(v) => v && changePhoto({ media: v })}
                    onUploaded={(m) => {
                        onUploaded(m);
                        changePhoto({ media: m.ulid });
                    }}
                />
            )}
            {open && (
                <div className="grid gap-2">
                    <input
                        aria-label="Title"
                        className={field}
                        value={e.title ?? d.title}
                        onChange={(ev) =>
                            setE({ ...e, title: ev.target.value })
                        }
                    />
                    <textarea
                        aria-label="Text"
                        className={field}
                        rows={14}
                        value={e.body ?? d.body}
                        onChange={(ev) => setE({ ...e, body: ev.target.value })}
                    />
                    <h4 className="font-medium">Facts to check</h4>
                    <ul className="list-disc pl-5">
                        {d.facts.map((f, i) => (
                            <li key={i}>
                                {f.fact} —{' '}
                                {f.source.startsWith('https://') ? (
                                    <a
                                        className="underline"
                                        href={f.source}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                    >
                                        source
                                    </a>
                                ) : f.source === 'mls-figures' ? (
                                    'your MLS figures'
                                ) : (
                                    'your own words'
                                )}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {manager && d.kind === 'post' && (
                <div className="grid gap-1 rounded-md bg-muted/40 p-3">
                    <p className="text-sm font-medium">
                        {d.share_to.length > 0
                            ? `Social media post, shared to ${d.share_to.join(', ')}`
                            : 'Social media post (not shared yet: choose your pages under "Share new posts to" below)'}
                    </p>
                    <textarea
                        aria-label="Social media post"
                        className={field}
                        rows={4}
                        maxLength={2000}
                        value={words}
                        disabled={d.share_to.length === 0}
                        onChange={(ev) =>
                            setE({ ...e, share_text: ev.target.value })
                        }
                    />
                    <p className="text-xs text-muted-foreground">
                        The link to the post and the photo are added for each
                        network.
                    </p>
                </div>
            )}
            {manager ? (
                <div className="flex flex-wrap gap-2">
                    <Button
                        size="lg"
                        onClick={() =>
                            router.post(
                                `/settings/blog-writer/drafts/${d.ulid}/approve`,
                                {
                                    title: e.title ?? '',
                                    body: e.body ?? '',
                                    share_text: e.share_text ?? '',
                                },
                                opts,
                            )
                        }
                    >
                        {d.share_to.length > 0
                            ? 'Approve: publish and share'
                            : 'Approve and publish'}
                    </Button>
                    <Button
                        size="lg"
                        variant="outline"
                        onClick={() =>
                            router.post(
                                `/settings/blog-writer/drafts/${d.ulid}/reject`,
                                {
                                    why:
                                        window.prompt(
                                            'Why? (helps the writer)',
                                        ) ?? '',
                                },
                                opts,
                            )
                        }
                    >
                        Not this one
                    </Button>
                </div>
            ) : (
                <p className="text-sm text-muted-foreground">
                    Your broker approves posts before they go on the website.
                </p>
            )}
        </article>
    );
}
