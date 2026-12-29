import { Link, usePage } from '@inertiajs/react';
import {
    MicIcon,
    PaperclipIcon,
    SendIcon,
    SparklesIcon,
    XIcon,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';

import { AnswerFeedback } from '@/components/ai/answer-feedback';
import {
    ALLY_MENU_HINTS,
    ALLY_PAGE_HINTS,
} from '@/components/assistant/ally-hints';
import { useCurrentMenu } from '@/components/menu/current-menu';
import { VoiceButton } from '@/components/crm/voice-button';
import { Button } from '@/components/ui/button';
import { getJson, postForm, postJson } from '@/lib/http';
import { pressedKey } from '@/lib/pressed-key';

type Turn = {
    ulid: string;
    role: 'person' | 'assistant' | 'card';
    text: string | null;
    status: string | null;
    at: string;
    card: {
        type: 'preview' | 'connect' | null;
        title: string | null;
        preview: Record<string, unknown> | null;
        page: string | null;
        question: string | null;
    } | null;
};
type Reply = { conversation: string | null; turns: Turn[] };

const label = (k: string) => k.replaceAll('_', ' ');
const show = (v: unknown): string =>
    Array.isArray(v)
        ? v.map(show).join(', ')
        : v !== null && typeof v === 'object'
          ? Object.entries(v as Record<string, unknown>)
                .map(([k, x]) => `${label(k)}: ${show(x)}`)
                .join('; ')
          : typeof v === 'string' ||
              typeof v === 'number' ||
              typeof v === 'boolean'
            ? String(v)
            : '';

/**
 * UX2: a question to try on this page, the first time it is opened in this visit (closed for the rest of the visit).
 * Wide screens only: on phones the button stays alone so it never covers the page.
 */
function usePageHint(): { hint: string | null; closeHint: () => void } {
    const { group, item } = useCurrentMenu();
    const { tenant } = usePage().props;
    const href = item?.href ?? null;
    const text =
        tenant?.isHq || !group
            ? null
            : ((href ? ALLY_PAGE_HINTS[href] : undefined) ??
              ALLY_MENU_HINTS[group.key ?? group.label] ??
              null);
    const key = `ally-hint:${href ?? ''}`;
    const [closed, setClosed] = useState<string[]>([]);
    // QA 28 Dec (FB-30): one tip a day at most (not one per page), gone by itself after a few seconds, and never
    // again once someone says so. Read once per page, so a tip that shows stays put while the page is open.
    const today = new Date().toISOString().slice(0, 10);
    const seen = useMemo(() => {
        if (typeof window === 'undefined') {
            return true;
        }
        try {
            return (
                window.localStorage.getItem('ally-hint:off') === '1' ||
                window.localStorage.getItem('ally-hint:day') === today ||
                window.sessionStorage.getItem(key) === '1'
            );
        } catch {
            return false;
        }
    }, [key, today]);
    const [expired, setExpired] = useState(false);
    useEffect(() => {
        if (text === null || seen) {
            return;
        }
        const t = window.setTimeout(() => {
            try {
                window.sessionStorage.setItem(key, '1');
                window.localStorage.setItem('ally-hint:day', today);
            } catch {
                // Private windows can refuse storage; the hint then shows on each visit.
            }
        }, 1500);
        const hide = window.setTimeout(() => setExpired(true), 12000);

        return () => {
            window.clearTimeout(t);
            window.clearTimeout(hide);
        };
    }, [key, seen, text, today]);

    return {
        hint:
            text !== null && !seen && !expired && !closed.includes(key)
                ? text
                : null,
        closeHint: () => {
            setClosed((c) => [...c, key]);
            try {
                window.sessionStorage.setItem(key, '1');
            } catch {
                // See above.
            }
        },
    };
}

function AllyHint({
    text,
    onAsk,
    onClose,
}: {
    text: string;
    onAsk: () => void;
    onClose: () => void;
}) {
    return (
        <div className="fixed right-4 bottom-[4.5rem] z-40 hidden max-w-[19rem] items-start gap-2 rounded-2xl rounded-br-md border bg-background p-3 shadow-lg md:flex">
            <button type="button" onClick={onAsk} className="grid text-left">
                <span className="text-sm font-semibold">Ask Ally</span>
                <span className="text-sm text-muted-foreground">
                    Try: "{text}"
                </span>
            </button>
            <span className="grid justify-items-end gap-1">
                <button
                    type="button"
                    onClick={onClose}
                    aria-label="Close this tip"
                    className="rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                >
                    <XIcon className="size-4" aria-hidden="true" />
                </button>
                <button
                    type="button"
                    className="text-xs whitespace-nowrap text-muted-foreground underline"
                    onClick={() => {
                        try {
                            window.localStorage.setItem('ally-hint:off', '1');
                        } catch {
                            // Storage refused: closed for this page only.
                        }
                        onClose();
                    }}
                >
                    No more tips
                </button>
            </span>
        </div>
    );
}

/**
 * "Your AI Assistant" (specs/know/03): bottom-right on every back-office page; also Ctrl/⌘ J. Type or speak.
 * It answers from the person's own data, uses connected apps, asks when something is missing, offers to connect an
 * app, and shows a preview before changing anything (nothing happens until "Do it").
 */
export function YourAiAssistant() {
    const page = usePage();
    const [open, setOpen] = useState(false);
    useEffect(() => {
        if (!open) {
            return;
        }
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') {
                setOpen(false);
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [open]);
    const [turns, setTurns] = useState<Turn[]>([]);
    const [conversation, setConversation] = useState<string | null>(null);
    const [text, setText] = useState('');
    // Files to work with (a contract PDF, a phone photo): held privately for a day until a skill files them on a deal.
    const [files, setFiles] = useState<{ id: string; name: string }[]>([]);
    const [uploading, setUploading] = useState(false);
    const fileInput = useRef<HTMLInputElement>(null);
    const attach = (list: FileList | null) => {
        const file = list?.[0];
        if (!file || files.length >= 3) {
            return;
        }
        const form = new FormData();
        form.append('file', file);
        setUploading(true);
        setError(null);
        postForm<{ id: string; name: string }>('/assistant/attachments', form)
            .then((f) => setFiles((now) => [...now, f]))
            .catch((e: Error) => setError(e.message))
            .finally(() => {
                setUploading(false);
                if (fileInput.current) {
                    fileInput.current.value = '';
                }
            });
    };
    const [listen, setListen] = useState(0);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [people, setPeople] = useState<
        { key: string; label: string }[] | null
    >(null);
    const [handedOff, setHandedOff] = useState<string | null>(null);
    const loaded = useRef(false);
    const end = useRef<HTMLDivElement | null>(null);
    const { hint, closeHint } = usePageHint();

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (pressedKey(e) === 'j' && (e.metaKey || e.ctrlKey)) {
                e.preventDefault();
                setOpen((v) => !v);
            }
        };
        // Simple mode's "Talk to RightAlly" button (SM1) opens the assistant from anywhere.
        const onOpen = () => setOpen(true);
        // SX4: the microphone button on every page opens the assistant and starts listening.
        const onListen = () => {
            setOpen(true);
            setListen((n) => n + 1);
        };
        // UX2: search's "Ask Ally" opens the assistant with the words typed or said.
        const onAsk = (e: Event) => {
            const t = (e as CustomEvent<string>).detail;
            if (typeof t === 'string' && t !== '') {
                setText(t);
            }
            setOpen(true);
        };
        window.addEventListener('keydown', onKey);
        window.addEventListener('assistant:ask', onAsk);
        window.addEventListener('assistant:open', onOpen);
        window.addEventListener('assistant:listen', onListen);
        return () => {
            window.removeEventListener('keydown', onKey);
            window.removeEventListener('assistant:ask', onAsk);
            window.removeEventListener('assistant:open', onOpen);
            window.removeEventListener('assistant:listen', onListen);
        };
    }, []);

    useEffect(() => {
        if (open && !loaded.current) {
            loaded.current = true;
            getJson<Reply>('/assistant')
                .then((r) => {
                    setConversation(r.conversation);
                    setTurns(r.turns);
                })
                .catch(() => undefined);
        }
    }, [open]);

    useEffect(() => {
        end.current?.scrollIntoView({ block: 'end' });
    }, [turns]);

    const merge = (r: Reply) => {
        setConversation(r.conversation);
        setTurns((old) => {
            const seen = new Map(old.map((t) => [t.ulid, t]));
            r.turns.forEach((t) => seen.set(t.ulid, t));
            return [...seen.values()].sort((a, b) =>
                a.ulid.localeCompare(b.ulid),
            );
        });
    };

    const ask = useCallback(
        (question: string) => {
            const q =
                question.trim() ||
                (files.length > 0 ? 'Here is a document.' : '');
            if (q === '' || busy || uploading) {
                return;
            }
            setBusy(true);
            setError(null);
            setText('');
            const attachments = files.map((f) => f.id);
            setFiles([]);
            postJson<Reply>('/assistant/ask', {
                text: q,
                conversation,
                path: page.url,
                title: document.title,
                attachments,
            })
                .then(merge)
                .catch((e: Error) => setError(e.message))
                .finally(() => setBusy(false));
        },
        [busy, conversation, page.url, files, uploading],
    );

    // AS1: hand the conversation to a person (the broker, or RightAlly support).
    const showPeople = () =>
        getJson<{ targets: { key: string; label: string }[] }>(
            '/assistant/handoffs',
        )
            .then((r) => setPeople(r.targets))
            .catch(() => setPeople([]));
    const handOff = (target: string) => {
        if (!conversation) {
            return;
        }
        setBusy(true);
        postJson<{ message: string }>('/assistant/handoff', {
            target,
            conversation,
        })
            .then((r) => {
                setHandedOff(r.message);
                setPeople(null);
            })
            .catch((e: Error) => setError(e.message))
            .finally(() => setBusy(false));
    };

    const doIt = (t: Turn) => {
        setBusy(true);
        postJson<Reply>(`/assistant/turns/${t.ulid}/do`, {})
            .then(merge)
            .catch((e: Error) => setError(e.message))
            .finally(() => setBusy(false));
    };
    const cancel = (t: Turn) =>
        postJson(`/assistant/turns/${t.ulid}/cancel`, {}).then(() =>
            setTurns((old) =>
                old.map((x) =>
                    x.ulid === t.ulid ? { ...x, status: 'cancelled' } : x,
                ),
            ),
        );

    if (!open) {
        // MN3: one button for typing and talking: the left part opens the assistant, the microphone starts listening.
        // UX2: on phones Ally is in the top bar instead, so nothing floats over the page.
        return (
            <>
                {hint && (
                    <AllyHint
                        text={hint}
                        onAsk={() => {
                            setText(hint);
                            setOpen(true);
                        }}
                        onClose={closeHint}
                    />
                )}
                <div className="fixed right-4 bottom-20 z-40 hidden items-center overflow-hidden rounded-full bg-primary text-primary-foreground shadow-lg md:bottom-4 md:flex">
                    <button
                        type="button"
                        className="flex h-11 items-center gap-2 pr-3 pl-4 font-medium hover:bg-primary-foreground/10"
                        onClick={() => setOpen(true)}
                        aria-label="Open Your AI Assistant (Ctrl J)"
                    >
                        <SparklesIcon aria-hidden="true" className="size-4" />
                        <span className="hidden sm:inline">
                            Your AI Assistant
                        </span>
                    </button>
                    <button
                        type="button"
                        className="flex h-11 items-center border-l border-primary-foreground/25 pr-4 pl-3 hover:bg-primary-foreground/10"
                        onClick={() =>
                            window.dispatchEvent(new Event('assistant:listen'))
                        }
                        aria-label="Talk to Your AI Assistant"
                        title="Talk to Your AI Assistant"
                    >
                        <MicIcon aria-hidden="true" className="size-5" />
                    </button>
                </div>
            </>
        );
    }

    return (
        <section
            aria-label="Your AI Assistant"
            className="fixed right-0 bottom-0 z-50 flex h-[85vh] w-full flex-col border bg-background shadow-xl sm:right-4 sm:bottom-4 sm:h-[36rem] sm:w-[26rem] sm:rounded-xl"
        >
            <header className="flex items-center justify-between border-b px-4 py-2">
                <p className="flex items-center gap-2 font-medium">
                    <SparklesIcon aria-hidden="true" className="size-4" />
                    Your AI Assistant
                </p>
                {/* QA 17 Dec (Deeksha B028): a Close button with its word (an icon alone was missed), and Esc closes too. */}
                <Button
                    variant="outline"
                    size="sm"
                    onClick={() => setOpen(false)}
                >
                    <XIcon aria-hidden="true" /> Close
                </Button>
            </header>
            <div className="flex-1 space-y-3 overflow-y-auto p-4 text-sm">
                {turns.length === 0 && (
                    <p className="text-muted-foreground">
                        Ask about your contacts, deals, tasks or money, or ask
                        me to do something in RightAlly or a connected app. For
                        example: “Who should I call today?” or “What's due on my
                        deals this week?”. I'm an AI and I only see what you can
                        see.
                    </p>
                )}
                {turns.map((t) => (
                    <div
                        key={t.ulid}
                        className={
                            t.role === 'person'
                                ? 'ml-8 rounded-lg bg-primary p-2 text-primary-foreground'
                                : 'mr-8 rounded-lg bg-muted p-2'
                        }
                    >
                        {t.text && (
                            <p className="whitespace-pre-wrap">{t.text}</p>
                        )}
                        {t.role === 'assistant' && t.text && (
                            <AnswerFeedback
                                feature="ai.assistant"
                                refId={t.ulid}
                            />
                        )}
                        {t.card?.type === 'preview' && (
                            <div className="mt-2 grid gap-2 rounded-md border bg-background p-2">
                                <ul className="grid gap-1">
                                    {Object.entries(t.card.preview ?? {}).map(
                                        ([k, v]) => (
                                            <li key={k}>
                                                <span className="text-muted-foreground">
                                                    {label(k)}:
                                                </span>{' '}
                                                {show(v)}
                                            </li>
                                        ),
                                    )}
                                </ul>
                                {t.status === 'waiting' ? (
                                    <div className="flex gap-2">
                                        <Button
                                            size="sm"
                                            disabled={busy}
                                            onClick={() => doIt(t)}
                                        >
                                            Do it
                                        </Button>
                                        <Button
                                            size="sm"
                                            variant="outline"
                                            onClick={() => cancel(t)}
                                        >
                                            Cancel
                                        </Button>
                                    </div>
                                ) : (
                                    <p className="text-muted-foreground">
                                        {t.status === 'done'
                                            ? 'Done.'
                                            : 'Cancelled.'}
                                    </p>
                                )}
                            </div>
                        )}
                        {t.card?.type === 'connect' && (
                            <div className="mt-2 flex flex-wrap gap-2">
                                <Button size="sm" asChild>
                                    <Link href={t.card.page ?? '/apps'}>
                                        Connect {t.card.title}
                                    </Link>
                                </Button>
                                {t.card.question && (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        disabled={busy}
                                        onClick={() =>
                                            ask(t.card?.question ?? '')
                                        }
                                    >
                                        Carry on
                                    </Button>
                                )}
                            </div>
                        )}
                    </div>
                ))}
                {conversation &&
                    turns.length > 0 &&
                    people === null &&
                    !handedOff && (
                        <Button
                            size="sm"
                            variant="ghost"
                            className="justify-self-start"
                            onClick={showPeople}
                        >
                            Talk to a person instead
                        </Button>
                    )}
                {people !== null && (
                    <div
                        className="grid gap-2 rounded-md border p-2"
                        role="group"
                        aria-label="Who to ask"
                    >
                        <p>Who should I pass this conversation to?</p>
                        {people.length === 0 && (
                            <p className="text-muted-foreground">
                                There is nobody to pass it to here.
                            </p>
                        )}
                        <div className="flex flex-wrap gap-2">
                            {people.map((p) => (
                                <Button
                                    key={p.key}
                                    size="sm"
                                    disabled={busy}
                                    onClick={() => handOff(p.key)}
                                >
                                    {p.label}
                                </Button>
                            ))}
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => setPeople(null)}
                            >
                                Not now
                            </Button>
                        </div>
                    </div>
                )}
                {handedOff && (
                    <p role="status" className="rounded-md bg-muted/50 p-2">
                        {handedOff}
                    </p>
                )}
                {busy && <p className="text-muted-foreground">Thinking…</p>}
                {error && <p className="text-destructive">{error}</p>}
                <div ref={end} />
            </div>
            {files.length > 0 && (
                <ul
                    className="flex flex-wrap gap-1.5 border-t px-2 pt-2 text-xs"
                    aria-label="Attached files"
                >
                    {files.map((f) => (
                        <li
                            key={f.id}
                            className="inline-flex items-center gap-1 rounded-full bg-muted px-2 py-1"
                        >
                            <PaperclipIcon
                                className="size-3"
                                aria-hidden="true"
                            />
                            {f.name}
                            <button
                                type="button"
                                className="rounded-full p-0.5 hover:bg-background"
                                aria-label={`Remove ${f.name}`}
                                onClick={() =>
                                    setFiles((now) =>
                                        now.filter((x) => x.id !== f.id),
                                    )
                                }
                            >
                                <XIcon className="size-3" />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            <form
                className="flex items-center gap-2 border-t p-2"
                onSubmit={(e) => {
                    e.preventDefault();
                    ask(text);
                }}
            >
                <textarea
                    aria-label="Ask Your AI Assistant"
                    className="max-h-28 min-h-10 flex-1 resize-none rounded-md border bg-background px-3 py-2 text-sm"
                    rows={1}
                    maxLength={2000}
                    value={text}
                    placeholder="Ask or tell me what to do…"
                    onChange={(e) => setText(e.target.value)}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter' && !e.shiftKey) {
                            e.preventDefault();
                            ask(text);
                        }
                    }}
                />
                <input
                    ref={fileInput}
                    type="file"
                    className="hidden"
                    accept="application/pdf,image/jpeg,image/png,image/heic,.docx,audio/*,.m4a,.mp3,.wav,.webm,.ogg"
                    onChange={(e) => attach(e.target.files)}
                />
                <Button
                    type="button"
                    size="icon"
                    variant="ghost"
                    aria-label="Attach a document or photo"
                    title="Attach a contract PDF or a photo of a document"
                    disabled={uploading || files.length >= 3}
                    onClick={() => fileInput.current?.click()}
                >
                    <PaperclipIcon />
                </Button>
                <VoiceButton
                    onText={(t) => ask(t)}
                    label="Speak"
                    listen={listen}
                />
                <Button
                    type="submit"
                    size="icon"
                    aria-label="Send"
                    disabled={
                        busy ||
                        uploading ||
                        (text.trim() === '' && files.length === 0)
                    }
                >
                    <SendIcon />
                </Button>
            </form>
        </section>
    );
}
