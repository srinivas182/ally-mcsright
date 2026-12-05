import {
    ArrowDown,
    ArrowUp,
    Bold,
    Heading,
    HelpCircle,
    Image as ImageIcon,
    Italic,
    Link2,
    List,
    Lightbulb,
    type LucideIcon,
    Minus,
    Plus,
    Quote,
    Trash2,
    Type,
    Video,
} from 'lucide-react';
import { useRef, useState } from 'react';

import { MediaPicker, type MediaItem } from '@/components/sites/media-picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';

/** One block of a blog post (Modules\Sites\Content\BlogBlocks). */
export type Block = {
    id: string;
    type:
        | 'heading'
        | 'text'
        | 'image'
        | 'list'
        | 'tip'
        | 'quote'
        | 'faq'
        | 'video'
        | 'divider';
    text?: string;
    level?: 2 | 3;
    src?: string;
    alt?: string;
    caption?: string;
    ordered?: boolean;
    items?: string[] | { q: string; a: string }[];
    title?: string;
    url?: string;
};

type Kind = {
    type: Block['type'];
    label: string;
    hint: string;
    icon: LucideIcon;
    make: () => Omit<Block, 'id'>;
};

/** The blocks people can add, in plain words. */
export const KINDS: Kind[] = [
    {
        type: 'heading',
        label: 'Heading',
        hint: 'A title for the next part. Phrase it as a question people ask.',
        icon: Heading,
        make: () => ({ type: 'heading', level: 2, text: '' }),
    },
    {
        type: 'text',
        label: 'Text',
        hint: 'One or more paragraphs.',
        icon: Type,
        make: () => ({ type: 'text', text: '' }),
    },
    {
        type: 'image',
        label: 'Photo',
        hint: 'A photo with a short description and caption.',
        icon: ImageIcon,
        make: () => ({ type: 'image', src: '', alt: '', caption: '' }),
    },
    {
        type: 'list',
        label: 'List',
        hint: 'Bullet points or numbered steps.',
        icon: List,
        make: () => ({ type: 'list', ordered: false, items: [''] }),
    },
    {
        type: 'tip',
        label: 'Tip box',
        hint: 'A highlighted tip readers should not miss.',
        icon: Lightbulb,
        make: () => ({ type: 'tip', text: '' }),
    },
    {
        type: 'quote',
        label: 'Quote',
        hint: 'What a client said, or a quote worth repeating.',
        icon: Quote,
        make: () => ({ type: 'quote', text: '' }),
    },
    {
        type: 'faq',
        label: 'Questions and answers',
        hint: 'Google and AI assistants quote these.',
        icon: HelpCircle,
        make: () => ({
            type: 'faq',
            title: 'Questions',
            items: [{ q: '', a: '' }],
        }),
    },
    {
        type: 'video',
        label: 'YouTube video',
        hint: 'Paste a YouTube link.',
        icon: Video,
        make: () => ({ type: 'video', url: '', title: '' }),
    },
    {
        type: 'divider',
        label: 'Divider',
        hint: 'A line between parts of the post.',
        icon: Minus,
        make: () => ({ type: 'divider' }),
    },
];

let seq = 0;
export const newId = () => `b${Date.now().toString(36)}${(seq++).toString(36)}`;

/** Text that grows with what is typed, so people never scroll inside a small box. */
function GrowingText({
    value,
    onChange,
    placeholder,
    label,
    className = '',
    taRef,
}: {
    value: string;
    onChange: (v: string) => void;
    placeholder: string;
    label: string;
    className?: string;
    taRef?: React.RefObject<HTMLTextAreaElement | null>;
}) {
    return (
        <Textarea
            ref={taRef}
            aria-label={label}
            placeholder={placeholder}
            value={value}
            rows={Math.max(
                2,
                value.split('\n').length + Math.floor(value.length / 90),
            )}
            className={`resize-none border-0 bg-transparent px-0 text-base shadow-none focus-visible:ring-0 ${className}`}
            onChange={(e) => onChange(e.target.value)}
        />
    );
}

/** Text with Bold, Italic and Link buttons (kept as simple Markdown marks behind the scenes). */
function RichText({
    value,
    onChange,
    placeholder,
    label,
}: {
    value: string;
    onChange: (v: string) => void;
    placeholder: string;
    label: string;
}) {
    const ref = useRef<HTMLTextAreaElement | null>(null);
    const [linking, setLinking] = useState(false);
    const [url, setUrl] = useState('');
    const wrap = (before: string, after: string, fallback: string) => {
        const el = ref.current;
        const start = el?.selectionStart ?? value.length;
        const end = el?.selectionEnd ?? value.length;
        const picked = value.slice(start, end) || fallback;
        onChange(
            value.slice(0, start) + before + picked + after + value.slice(end),
        );
        requestAnimationFrame(() => {
            el?.focus();
            el?.setSelectionRange(
                start + before.length,
                start + before.length + picked.length,
            );
        });
    };
    const tool = (Icon: LucideIcon, name: string, act: () => void) => (
        <Button
            type="button"
            size="icon"
            variant="ghost"
            className="size-8"
            aria-label={name}
            title={name}
            onMouseDown={(e) => e.preventDefault()}
            onClick={act}
        >
            <Icon className="size-4" aria-hidden="true" />
        </Button>
    );

    return (
        <div className="grid gap-1">
            <div className="flex items-center gap-1">
                {tool(Bold, 'Bold', () => wrap('**', '**', 'bold words'))}
                {tool(Italic, 'Italic', () => wrap('*', '*', 'words'))}
                {tool(Link2, 'Add a link', () => setLinking(!linking))}
            </div>
            {linking && (
                <div className="flex flex-wrap items-center gap-2">
                    <Input
                        aria-label="Link address"
                        placeholder="https://… or /homes"
                        className="max-w-sm"
                        value={url}
                        onChange={(e) => setUrl(e.target.value)}
                    />
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={!/^(https:\/\/|\/)/.test(url.trim())}
                        onClick={() => {
                            wrap('[', `](${url.trim()})`, 'link text');
                            setUrl('');
                            setLinking(false);
                        }}
                    >
                        Add link to the selected words
                    </Button>
                </div>
            )}
            <GrowingText
                taRef={ref}
                label={label}
                placeholder={placeholder}
                value={value}
                onChange={onChange}
            />
        </div>
    );
}

/** The "+" between blocks: a menu of what can be added, in plain words. */
function AddBlock({
    onAdd,
    big = false,
}: {
    onAdd: (b: Block) => void;
    big?: boolean;
}) {
    const [open, setOpen] = useState(false);

    return (
        <div
            className={big ? 'py-2' : 'group relative flex justify-center py-1'}
        >
            <Button
                type="button"
                variant={big ? 'outline' : 'ghost'}
                size={big ? 'default' : 'sm'}
                className={
                    big
                        ? 'w-full border-dashed'
                        : 'h-7 opacity-60 group-hover:opacity-100 focus-visible:opacity-100'
                }
                aria-expanded={open}
                onClick={() => setOpen(!open)}
            >
                <Plus className="size-4" aria-hidden="true" />
                {big ? 'Add a block' : 'Add'}
            </Button>
            {open && (
                <div
                    className={`${big ? '' : 'absolute top-9 z-20'} mt-2 grid w-full max-w-xl gap-1 rounded-lg border bg-popover p-2 shadow-lg sm:grid-cols-2`}
                    role="menu"
                >
                    {KINDS.map((k) => (
                        <button
                            key={k.type}
                            type="button"
                            role="menuitem"
                            className="flex items-start gap-2 rounded-md p-2 text-left hover:bg-muted focus-visible:bg-muted"
                            onClick={() => {
                                onAdd({ id: newId(), ...k.make() } as Block);
                                setOpen(false);
                            }}
                        >
                            <k.icon
                                className="mt-0.5 size-4 shrink-0 text-primary"
                                aria-hidden="true"
                            />
                            <span>
                                <span className="block text-sm font-medium">
                                    {k.label}
                                </span>
                                <span className="block text-xs text-muted-foreground">
                                    {k.hint}
                                </span>
                            </span>
                        </button>
                    ))}
                </div>
            )}
        </div>
    );
}

/**
 * Owner's request (Dec 2026): a blog post built from blocks, like the website builder, instead of typing Markdown.
 * Each block can be moved up or down or removed; "+ Add" between blocks inserts a new one there.
 */
export function BlockEditor({
    blocks,
    onChange,
    media,
    onUploaded,
    site,
}: {
    blocks: Block[];
    onChange: (next: Block[]) => void;
    media: MediaItem[];
    onUploaded: (m: MediaItem) => void;
    site?: string;
}) {
    const set = (i: number, patch: Partial<Block>) =>
        onChange(blocks.map((b, n) => (n === i ? { ...b, ...patch } : b)));
    const insert = (at: number, b: Block) =>
        onChange([...blocks.slice(0, at), b, ...blocks.slice(at)]);
    const move = (i: number, by: -1 | 1) => {
        const j = i + by;
        if (j < 0 || j >= blocks.length) {
            return;
        }
        const next = [...blocks];
        [next[i], next[j]] = [next[j], next[i]];
        onChange(next);
    };

    return (
        <div className="grid">
            {blocks.map((b, i) => {
                const kind = KINDS.find((k) => k.type === b.type)!;

                return (
                    <div key={b.id}>
                        {i > 0 && <AddBlock onAdd={(nb) => insert(i, nb)} />}
                        <section
                            className="group/block rounded-lg border bg-background p-3 focus-within:border-primary"
                            aria-label={kind.label}
                        >
                            <div className="mb-1 flex items-center gap-2 text-xs text-muted-foreground">
                                <kind.icon
                                    className="size-3.5"
                                    aria-hidden="true"
                                />
                                <span>{kind.label}</span>
                                <span className="ml-auto flex gap-0.5">
                                    <Button
                                        type="button"
                                        size="icon"
                                        variant="ghost"
                                        className="size-7"
                                        aria-label="Move up"
                                        title="Move up"
                                        disabled={i === 0}
                                        onClick={() => move(i, -1)}
                                    >
                                        <ArrowUp
                                            className="size-3.5"
                                            aria-hidden="true"
                                        />
                                    </Button>
                                    <Button
                                        type="button"
                                        size="icon"
                                        variant="ghost"
                                        className="size-7"
                                        aria-label="Move down"
                                        title="Move down"
                                        disabled={i === blocks.length - 1}
                                        onClick={() => move(i, 1)}
                                    >
                                        <ArrowDown
                                            className="size-3.5"
                                            aria-hidden="true"
                                        />
                                    </Button>
                                    <Button
                                        type="button"
                                        size="icon"
                                        variant="ghost"
                                        className="size-7 text-destructive"
                                        aria-label="Remove this block"
                                        title="Remove (Undo brings it back)"
                                        onClick={() =>
                                            onChange(
                                                blocks.filter(
                                                    (_, n) => n !== i,
                                                ),
                                            )
                                        }
                                    >
                                        <Trash2
                                            className="size-3.5"
                                            aria-hidden="true"
                                        />
                                    </Button>
                                </span>
                            </div>
                            <BlockBody
                                block={b}
                                set={(p) => set(i, p)}
                                media={media}
                                onUploaded={onUploaded}
                                site={site}
                            />
                        </section>
                    </div>
                );
            })}
            <AddBlock big onAdd={(nb) => insert(blocks.length, nb)} />
        </div>
    );
}

function BlockBody({
    block: b,
    set,
    media,
    onUploaded,
    site,
}: {
    block: Block;
    set: (patch: Partial<Block>) => void;
    media: MediaItem[];
    onUploaded: (m: MediaItem) => void;
    site?: string;
}) {
    switch (b.type) {
        case 'heading':
            return (
                <div className="flex flex-wrap items-center gap-2">
                    <Input
                        aria-label="Heading"
                        placeholder="e.g. What does it cost to sell?"
                        className={`flex-1 border-0 px-0 font-semibold shadow-none focus-visible:ring-0 ${b.level === 3 ? 'text-lg' : 'text-2xl'}`}
                        value={b.text ?? ''}
                        onChange={(e) => set({ text: e.target.value })}
                    />
                    <div
                        className="flex rounded-md border text-xs"
                        role="group"
                        aria-label="Heading size"
                    >
                        {([2, 3] as const).map((l) => (
                            <button
                                key={l}
                                type="button"
                                aria-pressed={(b.level ?? 2) === l}
                                className={`px-2 py-1 ${(b.level ?? 2) === l ? 'bg-muted font-semibold' : ''}`}
                                onClick={() => set({ level: l })}
                            >
                                {l === 2 ? 'Large' : 'Small'}
                            </button>
                        ))}
                    </div>
                </div>
            );
        case 'text':
            return (
                <RichText
                    label="Text"
                    placeholder="Write here. Press Enter twice for a new paragraph."
                    value={b.text ?? ''}
                    onChange={(text) => set({ text })}
                />
            );
        case 'tip':
        case 'quote':
            return (
                <div
                    className={
                        b.type === 'tip'
                            ? 'rounded-md bg-primary/5 px-3'
                            : 'border-l-2 pl-3 italic'
                    }
                >
                    <RichText
                        label={b.type === 'tip' ? 'Tip' : 'Quote'}
                        placeholder={
                            b.type === 'tip'
                                ? 'e.g. Get your home inspected before you list.'
                                : 'e.g. "Sofia sold our home in 9 days." Jane, South Austin'
                        }
                        value={b.text ?? ''}
                        onChange={(text) => set({ text })}
                    />
                </div>
            );
        case 'image':
            return (
                <div className="grid gap-2">
                    <MediaPicker
                        label="Photo"
                        value={b.src || null}
                        media={media}
                        onChange={(v) => set({ src: v ?? '' })}
                        onUploaded={onUploaded}
                        site={site}
                    />
                    <Input
                        aria-label="Describe the photo"
                        placeholder="Describe the photo (for people who can't see it, and for Google)"
                        value={b.alt ?? ''}
                        onChange={(e) => set({ alt: e.target.value })}
                    />
                    <Input
                        aria-label="Caption"
                        placeholder="Caption under the photo (optional)"
                        value={b.caption ?? ''}
                        onChange={(e) => set({ caption: e.target.value })}
                    />
                </div>
            );
        case 'list': {
            const items = (b.items as string[] | undefined) ?? [''];
            const setItems = (next: string[]) => set({ items: next });

            return (
                <div className="grid gap-1">
                    <label className="flex items-center gap-2 text-xs">
                        <input
                            type="checkbox"
                            checked={b.ordered ?? false}
                            onChange={(e) => set({ ordered: e.target.checked })}
                        />
                        Numbered steps
                    </label>
                    {items.map((it, n) => (
                        <div key={n} className="flex items-center gap-2">
                            <span className="w-5 text-right text-muted-foreground">
                                {b.ordered ? `${n + 1}.` : '•'}
                            </span>
                            <Input
                                aria-label={`Point ${n + 1}`}
                                value={it}
                                placeholder="A point"
                                onChange={(e) =>
                                    setItems(
                                        items.map((x, k) =>
                                            k === n ? e.target.value : x,
                                        ),
                                    )
                                }
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter') {
                                        e.preventDefault();
                                        setItems([
                                            ...items.slice(0, n + 1),
                                            '',
                                            ...items.slice(n + 1),
                                        ]);
                                    }
                                }}
                            />
                            <Button
                                type="button"
                                size="icon"
                                variant="ghost"
                                className="size-7"
                                aria-label={`Remove point ${n + 1}`}
                                disabled={items.length === 1}
                                onClick={() =>
                                    setItems(items.filter((_, k) => k !== n))
                                }
                            >
                                <Trash2
                                    className="size-3.5"
                                    aria-hidden="true"
                                />
                            </Button>
                        </div>
                    ))}
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        className="justify-self-start"
                        onClick={() => setItems([...items, ''])}
                    >
                        <Plus className="size-3.5" aria-hidden="true" /> Add a
                        point
                    </Button>
                </div>
            );
        }
        case 'faq': {
            const items =
                (b.items as { q: string; a: string }[] | undefined) ?? [];
            const setItems = (next: { q: string; a: string }[]) =>
                set({ items: next });

            return (
                <div className="grid gap-2">
                    <Input
                        aria-label="Title"
                        className="font-semibold"
                        value={b.title ?? 'Questions'}
                        onChange={(e) => set({ title: e.target.value })}
                    />
                    {items.map((it, n) => (
                        <div
                            key={n}
                            className="grid gap-1 rounded-md border p-2"
                        >
                            <Input
                                aria-label={`Question ${n + 1}`}
                                placeholder="The question, as people ask it"
                                value={it.q}
                                onChange={(e) =>
                                    setItems(
                                        items.map((x, k) =>
                                            k === n
                                                ? { ...x, q: e.target.value }
                                                : x,
                                        ),
                                    )
                                }
                            />
                            <Textarea
                                aria-label={`Answer ${n + 1}`}
                                rows={2}
                                placeholder="A short, direct answer"
                                value={it.a}
                                onChange={(e) =>
                                    setItems(
                                        items.map((x, k) =>
                                            k === n
                                                ? { ...x, a: e.target.value }
                                                : x,
                                        ),
                                    )
                                }
                            />
                            <Button
                                type="button"
                                size="sm"
                                variant="ghost"
                                className="justify-self-end text-destructive"
                                onClick={() =>
                                    setItems(items.filter((_, k) => k !== n))
                                }
                            >
                                Remove this question
                            </Button>
                        </div>
                    ))}
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        className="justify-self-start"
                        onClick={() => setItems([...items, { q: '', a: '' }])}
                    >
                        <Plus className="size-3.5" aria-hidden="true" /> Add a
                        question
                    </Button>
                </div>
            );
        }
        case 'video': {
            const ok =
                /^https:\/\/(www\.|m\.)?(youtube\.com\/(watch\?v=|shorts\/|embed\/)|youtu\.be\/)[\w-]{6,}/.test(
                    (b.url ?? '').trim(),
                );

            return (
                <div className="grid gap-2">
                    <Input
                        aria-label="YouTube link"
                        placeholder="https://www.youtube.com/watch?v=…"
                        value={b.url ?? ''}
                        onChange={(e) => set({ url: e.target.value })}
                    />
                    <Input
                        aria-label="What the video is about"
                        placeholder="What the video is about (optional)"
                        value={b.title ?? ''}
                        onChange={(e) => set({ title: e.target.value })}
                    />
                    {(b.url ?? '') !== '' && (
                        <p
                            className={`text-xs ${ok ? 'text-muted-foreground' : 'text-destructive'}`}
                        >
                            {ok
                                ? 'The video plays here on the website.'
                                : 'Paste a link from YouTube (youtube.com or youtu.be).'}
                        </p>
                    )}
                </div>
            );
        }
        default:
            return <hr className="my-2" />;
    }
}

/** The post's text for AI help and word counts (the same marks the website uses). */
export function blocksToText(blocks: Block[]): string {
    return blocks
        .map((b) => {
            switch (b.type) {
                case 'heading':
                    return `${b.level === 3 ? '###' : '##'} ${b.text ?? ''}`;
                case 'tip':
                    return `> **Tip:** ${b.text ?? ''}`;
                case 'quote':
                    return `> ${b.text ?? ''}`;
                case 'list':
                    return ((b.items as string[]) ?? [])
                        .map((t, n) => (b.ordered ? `${n + 1}. ` : '- ') + t)
                        .join('\n');
                case 'faq':
                    return (
                        `## ${b.title ?? 'Questions'}\n\n` +
                        ((b.items as { q: string; a: string }[]) ?? [])
                            .map((i) => `**${i.q}** ${i.a}`)
                            .join('\n\n')
                    );
                case 'image':
                    return b.alt ? `![${b.alt}](${b.src ?? ''})` : '';
                case 'video':
                    return b.url
                        ? `[${b.title || 'Watch the video'}](${b.url})`
                        : '';
                case 'divider':
                    return '---';
                default:
                    return b.text ?? '';
            }
        })
        .filter((s) => s.trim() !== '')
        .join('\n\n');
}
