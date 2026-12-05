import { Head, Link } from '@inertiajs/react';

import { AiWriter } from '@/components/sites/ai-writer';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { PageHeader } from '@/components/ui/page-header';

type Post = {
    ulid: string;
    title: string;
    state: 'draft' | 'review' | 'returned' | 'live' | 'scheduled';
    updated_at: string | null;
    note: string | null;
};

const label: Record<Post['state'], string> = {
    draft: 'Draft',
    review: 'With your broker',
    returned: 'Change asked',
    live: 'Live',
    scheduled: 'Scheduled',
};
const tone: Record<Post['state'], 'secondary' | 'outline' | 'destructive'> = {
    draft: 'outline',
    review: 'secondary',
    returned: 'destructive',
    live: 'secondary',
    scheduled: 'outline',
};

/** My blog (Dec 2026): an agent's own posts for their website. */
export default function MyBlog({
    approval,
    website_live,
    blog_url,
    posts,
    places,
}: {
    places: { slug: string; name: string }[];
    approval: boolean;
    website_live: boolean;
    blog_url: string | null;
    posts: Post[];
}) {
    return (
        <>
            <Head title="My blog" />
            <div className="flex max-w-4xl flex-col gap-4 p-4 md:p-6">
                <PageHeader
                    title="My blog"
                    description="Posts for your own website, under your name. Local answers build trust and help people find you on Google and AI search."
                    actions={
                        <Button asChild size="sm">
                            <Link href="/my-blog/new">Write a post</Link>
                        </Button>
                    }
                />
                <ul className="grid gap-1 text-sm text-muted-foreground">
                    <li>
                        {approval
                            ? 'Your brokerage checks each post before it goes live. You get a notice when it is live, or a note if they ask for a change.'
                            : 'Your posts go live on your website as soon as you publish them.'}
                    </li>
                    <li>
                        Your posts appear on your website's Blog page, which is
                        added to your menu with your first live post.
                    </li>
                    {!website_live && (
                        <li>
                            Your website isn't published yet:{' '}
                            <Link
                                href="/settings/my-website"
                                className="underline"
                            >
                                publish it in My website
                            </Link>{' '}
                            so people can read your posts.
                        </li>
                    )}
                    {blog_url && (
                        <li>
                            <a
                                href={blog_url}
                                target="_blank"
                                rel="noreferrer"
                                className="underline"
                            >
                                See my blog
                            </a>
                        </li>
                    )}
                </ul>
                <AiWriter places={places} url="/my-blog/ai" />

                {posts.length === 0 ? (
                    <div className="rounded-lg border border-dashed p-8 text-center">
                        <p className="font-medium">No posts yet.</p>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Start with a question your clients ask you often,
                            like "What does it cost to sell a home in my area?"
                        </p>
                        <Button asChild className="mt-4">
                            <Link href="/my-blog/new">Write my first post</Link>
                        </Button>
                    </div>
                ) : (
                    <ul className="divide-y rounded-lg border">
                        {posts.map((p) => (
                            <li key={p.ulid} className="grid gap-1 p-3">
                                <div className="flex flex-wrap items-center gap-2">
                                    <Link
                                        href={`/my-blog/${p.ulid}`}
                                        className="font-medium hover:underline"
                                    >
                                        {p.title}
                                    </Link>
                                    <Badge variant={tone[p.state]}>
                                        {label[p.state]}
                                    </Badge>
                                </div>
                                {p.note && (
                                    <p className="text-sm text-muted-foreground">
                                        Your broker: {p.note}
                                    </p>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}
