import { Head, Link, router, useForm } from '@inertiajs/react';
import { Monitor, Redo2, Smartphone, Undo2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

import { confirmCredits } from '@/components/credit-consent';
import {
    BlockEditor,
    blocksToText,
    newId,
    type Block,
} from '@/components/sites/block-editor';
import { MediaPicker, type MediaItem } from '@/components/sites/media-picker';
import { SeoScore, type SeoChecks } from '@/components/sites/seo-score';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import {
    AiNotesPanel,
    type AiNotes,
    type AssistResult,
} from '@/components/sites/ai-notes';
import { postHtml, postJson } from '@/lib/http';
import { pressedKey } from '@/lib/pressed-key';

type Post = {
    ulid: string;
    title: string;
    slug: string;
    excerpt: string | null;
    body: string;
    category: string | null;
    cover_media: string | null;
    status: 'draft' | 'published';
    published_at: string | null;
    seo_title: string | null;
    meta_description: string | null;
    noindex: boolean;
    live: boolean;
    blocks: Block[];
};
type Props = {
    post: Post | null;
    check: SeoChecks | null;
    preview_url: string | null;
    live_url: string | null;
    categories: string[];
    media: MediaItem[];
    ai_notes: AiNotes;
    /** Dec 2026: set when an agent writes a post for their own website (My blog). */
    agent?: {
        approval: boolean;
        state: 'draft' | 'review' | 'returned' | 'live' | 'scheduled';
        note: string | null;
        site: string;
    };
};

const local = (iso: string | null) =>
    iso
        ? new Date(
              new Date(iso).getTime() - new Date().getTimezoneOffset() * 60000,
          )
              .toISOString()
              .slice(0, 16)
        : '';

/** A new post starts with a direct answer first: the shape that works best for Google and AI answers. */
const starter = (): Block[] => [
    { id: newId(), type: 'heading', level: 2, text: 'The short answer' },
    { id: newId(), type: 'text', text: '' },
    { id: newId(), type: 'heading', level: 2, text: 'The details' },
    { id: newId(), type: 'text', text: '' },
];

/**
 * Settings → Website → blog post, built from blocks (Dec 2026: heading, text, photo, list, tip, quote, questions,
 * video, divider) with a live preview in the website's own design, a a live search and AI-answer check, scheduling, cover image. Agents
 * use the same editor for My blog (with AI help from their own credits first, no scheduling) and "Send to my broker"
 * when the broker approves posts.
 */
export default function WebsitePost({
    post,
    check: initial,
    preview_url,
    live_url,
    categories,
    media: initialMedia,
    ai_notes,
    agent,
}: Props) {
    const base = agent ? '/my-blog' : '/settings/website/blog';
    const form = useForm({
        title: post?.title ?? '',
        slug: post?.slug ?? '',
        excerpt: post?.excerpt ?? '',
        blocks: post?.blocks?.length ? post.blocks : starter(),
        category: post?.category ?? '',
        cover_media: post?.cover_media ?? null,
        status: post?.status ?? 'draft',
        published_at: local(post?.published_at ?? null),
        seo_title: post?.seo_title ?? '',
        meta_description: post?.meta_description ?? '',
        noindex: post?.noindex ?? false,
    });
    const [check, setCheck] = useState<SeoChecks | null>(initial);
    const [media, setMedia] = useState<MediaItem[]>(initialMedia);
    const [aiBusy, setAiBusy] = useState<string | null>(null);
    const [aiNotes, setAiNotes] = useState<AiNotes>(ai_notes);
    const [aiError, setAiError] = useState<string | null>(null);
    const [panel, setPanel] = useState<'preview' | 'details'>('preview');
    const [device, setDevice] = useState<'computer' | 'phone'>('computer');
    const [previewHtml, setPreviewHtml] = useState<string | null>(null);
    const [previewError, setPreviewError] = useState<string | null>(null);
    const text = blocksToText(form.data.blocks);
    const empty = text.trim() === '';

    // Undo and redo for changes to the blocks (also Ctrl+Z and Ctrl+Shift+Z).
    const past = useRef<Block[][]>([]);
    const future = useRef<Block[][]>([]);
    const setBlocks = (next: Block[]) => {
        past.current = [...past.current.slice(-49), form.data.blocks];
        future.current = [];
        form.setData('blocks', next);
    };
    const undo = () => {
        const prev = past.current.pop();
        if (prev) {
            future.current.push(form.data.blocks);
            form.setData('blocks', prev);
        }
    };
    const redo = () => {
        const next = future.current.pop();
        if (next) {
            past.current.push(form.data.blocks);
            form.setData('blocks', next);
        }
    };
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            const target = e.target as HTMLElement | null;
            // Typing fields keep the browser's own undo.
            if (target?.closest('input, textarea, [contenteditable="true"]')) {
                return;
            }
            if ((e.ctrlKey || e.metaKey) && pressedKey(e) === 'z') {
                e.preventDefault();
                if (e.shiftKey) {
                    redo();
                } else {
                    undo();
                }
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    });
    // AI text comes back as Markdown; it is turned into blocks on the server.
    const asBlocks = async (markdown: string) => {
        const res = await postJson<{ blocks: Block[] }>(`${base}/blocks`, {
            body: markdown,
        });
        if (res.blocks.length > 0) {
            setBlocks(res.blocks);
        }
    };
    const assist = async <T,>(
        action: string,
        extra: Record<string, unknown>,
        apply: (r: T) => void | Promise<void>,
    ) => {
        if (!(await confirmCredits('ai.site_assist'))) {
            return;
        }
        setAiBusy(action);
        setAiError(null);
        try {
            const res = await postJson<AssistResult<T>>(
                '/settings/website/ai/assist',
                {
                    action,
                    title: form.data.title,
                    content: text,
                    ...(agent ? { site: agent.site } : {}),
                    ...extra,
                },
            );
            await apply(res.result);
            setAiNotes({ score: check?.score ?? 0, warnings: res.warnings });
        } catch (e) {
            setAiError(
                e instanceof Error
                    ? e.message
                    : 'AI help is not available right now.',
            );
        } finally {
            setAiBusy(null);
        }
    };

    // Re-check (search and AI answers) and refresh the preview as the post is written.
    useEffect(() => {
        if (form.data.title.trim() === '') {
            return;
        }
        const payload = {
            ...form.data,
            cover_media: form.data.cover_media ?? undefined,
            published_at: undefined,
        };
        const t = setTimeout(async () => {
            try {
                const res = await postJson<{ check: SeoChecks }>(
                    `${base}/check`,
                    payload,
                );
                setCheck(res.check);
            } catch {
                // the next change tries again
            }
            try {
                setPreviewHtml(await postHtml(`${base}/preview`, payload));
                setPreviewError(null);
            } catch (e) {
                setPreviewError(
                    e instanceof Error ? e.message : 'No preview just now.',
                );
            }
        }, 1000);
        return () => clearTimeout(t);
    }, [form.data, base]);

    const submit = (status: 'draft' | 'published') => {
        form.transform((d) =>
            agent
                ? { ...d, send: status === 'published' }
                : {
                      ...d,
                      status,
                      published_at: d.published_at
                          ? new Date(d.published_at).toISOString()
                          : null,
                  },
        );
        if (post) {
            form.put(`${base}/${post.ulid}`, {
                preserveScroll: true,
            });
        } else {
            form.post(base);
        }
    };
    const scheduled =
        form.data.published_at !== '' &&
        new Date(form.data.published_at) > new Date();

    return (
        <>
            <Head title={post ? `Edit: ${post.title}` : 'New post'} />
            <div className="grid w-full gap-4 p-4 md:p-6">
                <div className="flex flex-wrap items-center gap-2">
                    <Link href={base} className="text-sm text-muted-foreground">
                        {agent ? '← My blog' : '← Blog'}
                    </Link>
                    <span className="ml-2 flex">
                        <Button
                            type="button"
                            size="icon"
                            variant="ghost"
                            aria-label="Undo"
                            title="Undo"
                            disabled={past.current.length === 0}
                            onClick={undo}
                        >
                            <Undo2 aria-hidden="true" />
                        </Button>
                        <Button
                            type="button"
                            size="icon"
                            variant="ghost"
                            aria-label="Redo"
                            title="Redo"
                            disabled={future.current.length === 0}
                            onClick={redo}
                        >
                            <Redo2 aria-hidden="true" />
                        </Button>
                    </span>
                    <div className="ml-auto flex flex-wrap gap-2">
                        {live_url && (
                            <Button asChild size="sm" variant="ghost">
                                <a
                                    href={live_url}
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    View live
                                </a>
                            </Button>
                        )}
                        {preview_url && (
                            <Button asChild size="sm" variant="ghost">
                                <a
                                    href={preview_url}
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    Open saved preview
                                </a>
                            </Button>
                        )}
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={form.processing}
                            onClick={() => submit('draft')}
                        >
                            Save draft
                        </Button>
                        {agent && post?.live && (
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() =>
                                    router.post(
                                        `/my-blog/${post.ulid}/unpublish`,
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Take off my website
                            </Button>
                        )}
                        <Button
                            size="sm"
                            disabled={
                                form.processing || agent?.state === 'review'
                            }
                            onClick={() => submit('published')}
                        >
                            {agent
                                ? agent.approval
                                    ? agent.state === 'review'
                                        ? 'With your broker'
                                        : 'Send to my broker'
                                    : post?.live
                                      ? 'Update'
                                      : 'Publish'
                                : scheduled
                                  ? 'Schedule'
                                  : post?.live
                                    ? 'Update'
                                    : 'Publish'}
                        </Button>
                    </div>
                </div>
                {agent && agent.state === 'review' && (
                    <p className="rounded-lg border bg-muted/40 p-3 text-sm">
                        Your broker is checking this post. You will get a notice
                        when it is live or if they ask for a change.
                    </p>
                )}
                {agent && agent.state === 'returned' && agent.note && (
                    <div className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">
                        <p className="font-semibold">
                            Your broker asked for a change
                        </p>
                        <p className="mt-1 whitespace-pre-line">{agent.note}</p>
                        <p className="mt-1 text-xs">
                            Make the change, then press "Send to my broker"
                            again.
                        </p>
                    </div>
                )}
                {agent && agent.approval && agent.state !== 'review' && (
                    <p className="text-xs text-muted-foreground">
                        Your brokerage checks posts before they go live. A
                        change to a live post goes to your broker the same way.
                    </p>
                )}
                <div className="grid gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                    <div className="grid content-start gap-3 text-sm">
                        <Textarea
                            aria-label="Title"
                            rows={2}
                            className="resize-none border-0 bg-transparent px-0 text-2xl font-bold shadow-none focus-visible:ring-0 md:text-3xl"
                            placeholder="Title: the question your reader is asking"
                            value={form.data.title}
                            onChange={(e) =>
                                form.setData(
                                    'title',
                                    e.target.value.replace(/\n/g, ' '),
                                )
                            }
                        />
                        <BlockEditor
                            blocks={form.data.blocks}
                            onChange={setBlocks}
                            media={media}
                            onUploaded={(m) => setMedia([m, ...media])}
                            site={agent?.site}
                        />
                        {
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="text-xs font-medium">
                                    AI help (uses your AI credits):
                                </span>
                                {(
                                    ['improve', 'shorter', 'longer'] as const
                                ).map((mode) => (
                                    <Button
                                        key={mode}
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        disabled={aiBusy !== null || empty}
                                        onClick={() =>
                                            assist<string>(
                                                'rewrite',
                                                { mode },
                                                (t) =>
                                                    t !== ''
                                                        ? asBlocks(t)
                                                        : undefined,
                                            )
                                        }
                                    >
                                        {mode === 'improve'
                                            ? 'Improve'
                                            : mode === 'shorter'
                                              ? 'Shorter'
                                              : 'Longer'}
                                    </Button>
                                ))}
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    disabled={aiBusy !== null || empty}
                                    onClick={() =>
                                        assist<{ q: string; a: string }[]>(
                                            'faq',
                                            {},
                                            (items) => {
                                                if (items.length > 0) {
                                                    setBlocks([
                                                        ...form.data.blocks,
                                                        {
                                                            id: newId(),
                                                            type: 'faq',
                                                            title: 'Questions',
                                                            items,
                                                        },
                                                    ]);
                                                }
                                            },
                                        )
                                    }
                                >
                                    Add questions and answers
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    disabled={aiBusy !== null || empty}
                                    onClick={() =>
                                        assist<{
                                            seo_title: string;
                                            meta_description: string;
                                        }>('meta', {}, (m) =>
                                            form.setData({
                                                ...form.data,
                                                seo_title: m.seo_title,
                                                meta_description:
                                                    m.meta_description,
                                            }),
                                        )
                                    }
                                >
                                    Write search title and description
                                </Button>
                                {aiBusy !== null && (
                                    <span className="text-xs text-muted-foreground">
                                        Working…
                                    </span>
                                )}
                            </div>
                        }
                        {aiError && (
                            <p className="text-xs text-destructive">
                                {aiError}
                            </p>
                        )}
                        <AiNotesPanel notes={aiNotes} />
                        {Object.values(form.errors).map((m) => (
                            <p key={m} className="text-destructive">
                                {m}
                            </p>
                        ))}
                        {post && (
                            <Button
                                variant="ghost"
                                className="justify-self-start text-destructive"
                                onClick={() =>
                                    window.confirm('Delete this post?') &&
                                    router.delete(`${base}/${post.ulid}`)
                                }
                            >
                                Delete post
                            </Button>
                        )}
                    </div>
                    <aside className="grid content-start gap-3 text-sm xl:sticky xl:top-4 xl:max-h-[calc(100svh-2rem)] xl:overflow-y-auto">
                        <div
                            className="flex flex-wrap items-center gap-1"
                            role="tablist"
                            aria-label="Side panel"
                        >
                            {(
                                [
                                    ['preview', 'Preview'],
                                    ['details', 'Photo, summary and search'],
                                ] as const
                            ).map(([key, label]) => (
                                <Button
                                    key={key}
                                    type="button"
                                    role="tab"
                                    aria-selected={panel === key}
                                    size="sm"
                                    variant={
                                        panel === key ? 'secondary' : 'ghost'
                                    }
                                    onClick={() => setPanel(key)}
                                >
                                    {label}
                                </Button>
                            ))}
                            {panel === 'preview' && (
                                <span className="ml-auto flex">
                                    <Button
                                        type="button"
                                        size="icon"
                                        variant={
                                            device === 'computer'
                                                ? 'secondary'
                                                : 'ghost'
                                        }
                                        aria-label="As on a computer"
                                        title="As on a computer"
                                        onClick={() => setDevice('computer')}
                                    >
                                        <Monitor aria-hidden="true" />
                                    </Button>
                                    <Button
                                        type="button"
                                        size="icon"
                                        variant={
                                            device === 'phone'
                                                ? 'secondary'
                                                : 'ghost'
                                        }
                                        aria-label="As on a phone"
                                        title="As on a phone"
                                        onClick={() => setDevice('phone')}
                                    >
                                        <Smartphone aria-hidden="true" />
                                    </Button>
                                </span>
                            )}
                        </div>
                        {panel === 'preview' ? (
                            <div className="overflow-hidden rounded-lg border bg-muted/30">
                                {previewHtml ? (
                                    <iframe
                                        title="Preview of the post"
                                        // No scripts or forms: the preview is only for looking at.
                                        sandbox=""
                                        srcDoc={previewHtml}
                                        className={`mx-auto block h-[75svh] bg-white ${device === 'phone' ? 'w-[390px] max-w-full border-x' : 'w-full'}`}
                                    />
                                ) : (
                                    <p className="p-6 text-center text-muted-foreground">
                                        {previewError ??
                                            (form.data.title.trim() === ''
                                                ? 'Give the post a title to see the preview.'
                                                : 'Making the preview…')}
                                    </p>
                                )}
                            </div>
                        ) : (
                            <>
                                <div className="rounded-lg border p-3">
                                    <SeoScore check={check} />
                                </div>
                                <div className="grid gap-2 rounded-lg border p-3">
                                    <MediaPicker
                                        label="Cover image"
                                        value={form.data.cover_media}
                                        media={media}
                                        onChange={(v) =>
                                            form.setData('cover_media', v)
                                        }
                                        onUploaded={(m) =>
                                            setMedia([m, ...media])
                                        }
                                        site={agent?.site}
                                    />
                                    <label className="grid gap-1 text-xs font-medium">
                                        Category
                                        <Input
                                            list="categories"
                                            value={form.data.category}
                                            onChange={(e) =>
                                                form.setData(
                                                    'category',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                        <datalist id="categories">
                                            {categories.map((c) => (
                                                <option key={c} value={c} />
                                            ))}
                                        </datalist>
                                    </label>
                                    <label className="grid gap-1 text-xs font-medium">
                                        Summary (shown on the blog and in search
                                        results)
                                        <Textarea
                                            rows={3}
                                            maxLength={300}
                                            value={form.data.excerpt}
                                            onChange={(e) =>
                                                form.setData(
                                                    'excerpt',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                    </label>
                                    {!agent && (
                                        <label className="grid gap-1 text-xs font-medium">
                                            Publish date and time (later to
                                            schedule)
                                            <Input
                                                type="datetime-local"
                                                value={form.data.published_at}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'published_at',
                                                        e.target.value,
                                                    )
                                                }
                                            />
                                        </label>
                                    )}
                                </div>
                                <div className="grid gap-2 rounded-lg border p-3">
                                    <h2 className="font-semibold">Search</h2>
                                    <label className="grid gap-1 text-xs font-medium">
                                        Address
                                        <Input
                                            value={form.data.slug}
                                            placeholder="from the title"
                                            onChange={(e) =>
                                                form.setData(
                                                    'slug',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                    </label>
                                    <label className="grid gap-1 text-xs font-medium">
                                        Search title (optional)
                                        <Input
                                            maxLength={70}
                                            value={form.data.seo_title}
                                            onChange={(e) =>
                                                form.setData(
                                                    'seo_title',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                    </label>
                                    <label className="grid gap-1 text-xs font-medium">
                                        Search description (optional)
                                        <Textarea
                                            rows={2}
                                            maxLength={300}
                                            value={form.data.meta_description}
                                            onChange={(e) =>
                                                form.setData(
                                                    'meta_description',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                    </label>
                                    <label className="flex items-center gap-2 text-xs">
                                        <input
                                            type="checkbox"
                                            checked={form.data.noindex}
                                            onChange={(e) =>
                                                form.setData(
                                                    'noindex',
                                                    e.target.checked,
                                                )
                                            }
                                        />{' '}
                                        Hide from search engines
                                    </label>
                                </div>
                            </>
                        )}
                    </aside>
                </div>
            </div>
        </>
    );
}
