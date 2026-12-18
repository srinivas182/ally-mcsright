import { router, usePage } from '@inertiajs/react';
import { PlusIcon, SearchIcon, SparklesIcon } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';

import { VoiceButton } from '@/components/crm/voice-button';
import { NavIcon } from '@/components/nav-icon';
import { Button } from '@/components/ui/button';
import {
    Command,
    CommandEmpty,
    CommandGroup,
    CommandInput,
    CommandItem,
    CommandList,
} from '@/components/ui/command';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { shellWords } from '@/lib/shell-words';

/** UX2: things to do straight from search, each shown only when its page is in this person's menu. */
const ACTIONS: { title: string; href: string; page: string; words: string }[] =
    [
        {
            title: 'Add a contact',
            href: '/contacts',
            page: '/contacts',
            words: 'add new contact person client',
        },
        {
            title: 'Add a lead',
            href: '/leads',
            page: '/leads',
            words: 'add new lead enquiry assign',
        },
        {
            title: 'Start a deal',
            href: '/deals',
            page: '/deals',
            words: 'start new deal transaction offer contract',
        },
        {
            title: 'Add a task',
            href: '/tasks',
            page: '/tasks',
            words: 'add new task todo reminder',
        },
        {
            title: 'Make a design',
            href: '/studio/create',
            page: '/studio',
            words: 'make new design flyer graphic post',
        },
        {
            title: 'New automation',
            href: '/automations/new',
            page: '/automations',
            words: 'new automation follow up drip',
        },
        {
            title: 'New ad',
            href: '/ads/new',
            page: '/ads',
            words: 'new ad advert facebook google',
        },
        {
            title: 'Write a blog post',
            href: '/settings/website/blog/new',
            page: '/settings/website/blog',
            words: 'write new blog post article',
        },
    ];

type Group = {
    key: string;
    label: string;
    items: { title: string; subtitle: string | null; href: string }[];
};

/**
 * Ctrl/⌘ K, or the search button: universal search (PW1, specs/core/17). Pages from the menu, plus contacts, deals,
 * listings and people the person may see, found on the server as they type. Since Dec 2026 also every page by its
 * menu ("System"), a former name or an everyday word ("watchtower"), and the tabs and sections inside pages.
 */
export function CommandBar() {
    const { navigation, simple, tenant } = usePage().props;
    const w = shellWords(simple?.locale);
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [groups, setGroups] = useState<Group[]>([]);
    const [loading, setLoading] = useState(false);

    useEffect(() => {
        function onKey(event: KeyboardEvent) {
            if (
                event.key.toLowerCase() === 'k' &&
                (event.metaKey || event.ctrlKey)
            ) {
                event.preventDefault();
                setOpen((value) => !value);
            }
        }
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, []);

    useEffect(() => {
        const q = query.trim();
        if (!open || q.length < 2) {
            setGroups([]);
            setLoading(false);
            return;
        }
        const controller = new AbortController();
        setLoading(true);
        const timer = window.setTimeout(() => {
            fetch(`/search?q=${encodeURIComponent(q)}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: controller.signal,
            })
                .then((r) => (r.ok ? r.json() : { groups: [] }))
                .then((data: { groups: Group[] }) =>
                    setGroups(data.groups ?? []),
                )
                .catch(() => undefined)
                .finally(() => setLoading(false));
        }, 250);
        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [query, open]);

    // Dec 2026: the server also finds pages by menu name and everyday words, and tabs inside pages ("Pages and
    // tabs"); a menu page it already listed isn't shown twice.
    const pages = useMemo(() => {
        const q = query.trim().toLowerCase();
        const found = new Set(
            groups.flatMap((group) => group.items.map((item) => item.href)),
        );
        return navigation
            .map((group) => ({
                ...group,
                items: group.items.filter(
                    (item) =>
                        (q === '' ||
                            item.title.toLowerCase().includes(q) ||
                            (item.about ?? '').toLowerCase().includes(q)) &&
                        !found.has(item.href),
                ),
            }))
            .filter((group) => group.items.length > 0);
    }, [navigation, query, groups]);

    // UX2: actions whose words match what was typed or said.
    const actions = useMemo(() => {
        const q = query.trim().toLowerCase();
        if (q.length < 2) {
            return [];
        }
        const mine = new Set(
            navigation.flatMap((g) => g.items.map((i) => i.href)),
        );

        return ACTIONS.filter(
            (a) =>
                mine.has(a.page) &&
                (a.title.toLowerCase().includes(q) ||
                    q.split(/\s+/).every((w) => a.words.includes(w))),
        ).slice(0, 3);
    }, [navigation, query]);

    const askAlly = () => {
        const text = query.trim();
        setOpen(false);
        setQuery('');
        window.dispatchEvent(
            new CustomEvent('assistant:ask', { detail: text }),
        );
    };

    const go = (href: string) => {
        setOpen(false);
        setQuery('');
        router.visit(href);
    };

    return (
        <>
            {/* QA3: on a phone just the magnifier, so the top bar fits the screen. */}
            <Button
                variant="outline"
                size="sm"
                aria-label={w.searchButton}
                className="size-11 shrink-0 justify-center gap-2 p-0 text-muted-foreground sm:h-9 sm:w-56 sm:justify-start sm:px-3"
                onClick={() => setOpen(true)}
            >
                <SearchIcon aria-hidden="true" />
                <span className="hidden @3xl/topbar:inline">
                    {w.searchButton}
                </span>
                <kbd className="ml-auto hidden rounded border px-1 text-xs @3xl/topbar:inline">
                    Ctrl K
                </kbd>
            </Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="overflow-hidden p-0">
                    <DialogTitle className="sr-only">
                        {w.searchTitle}
                    </DialogTitle>
                    <DialogDescription className="sr-only">
                        {w.searchHint}
                    </DialogDescription>
                    <Command shouldFilter={false}>
                        <div className="flex items-center gap-1 border-b pr-2 [&_[data-slot=command-input-wrapper]]:flex-1 [&_[data-slot=command-input-wrapper]]:border-b-0">
                            <CommandInput
                                placeholder={w.searchPlaceholder}
                                value={query}
                                onValueChange={setQuery}
                                className="text-base"
                            />
                            {/* UX2: say it instead of typing (the recording becomes text, never stored). */}
                            <VoiceButton
                                label="Say what you are looking for"
                                onText={(t) => setQuery(t)}
                            />
                        </div>
                        <CommandList>
                            {loading && groups.length === 0 && (
                                <p
                                    role="status"
                                    className="p-3 text-sm text-muted-foreground"
                                >
                                    {w.searching}
                                </p>
                            )}
                            {!loading &&
                                pages.length === 0 &&
                                groups.length === 0 &&
                                actions.length === 0 && (
                                    <CommandEmpty>
                                        {query.trim().length < 2
                                            ? w.typeMore
                                            : w.nothing}
                                    </CommandEmpty>
                                )}
                            {actions.length > 0 && (
                                <CommandGroup heading="Do it">
                                    {actions.map((a) => (
                                        <CommandItem
                                            key={a.title}
                                            value={`do:${a.title}`}
                                            onSelect={() => go(a.href)}
                                        >
                                            <PlusIcon
                                                aria-hidden="true"
                                                className="size-4"
                                            />
                                            {a.title}
                                        </CommandItem>
                                    ))}
                                </CommandGroup>
                            )}
                            {groups.map((group) => (
                                <CommandGroup
                                    key={group.key}
                                    heading={group.label}
                                >
                                    {group.items.map((item) => (
                                        <CommandItem
                                            key={item.href}
                                            value={item.href}
                                            onSelect={() => go(item.href)}
                                        >
                                            <span className="grid">
                                                <span>{item.title}</span>
                                                {item.subtitle && (
                                                    <span className="text-xs text-muted-foreground">
                                                        {item.subtitle}
                                                    </span>
                                                )}
                                            </span>
                                        </CommandItem>
                                    ))}
                                </CommandGroup>
                            ))}
                            {pages.map((group) => (
                                <CommandGroup
                                    key={group.label}
                                    heading={
                                        groups.length > 0
                                            ? `${w.pages} · ${group.label}`
                                            : group.label
                                    }
                                >
                                    {group.items.map((item) => (
                                        <CommandItem
                                            key={item.href}
                                            value={item.href}
                                            onSelect={() => go(item.href)}
                                        >
                                            <NavIcon
                                                name={item.icon}
                                                className="size-4"
                                            />
                                            {item.title}
                                        </CommandItem>
                                    ))}
                                </CommandGroup>
                            ))}
                            {query.trim().length >= 3 && !tenant?.isHq && (
                                <CommandGroup heading="Not finding it?">
                                    <CommandItem
                                        value="ask-ally"
                                        onSelect={askAlly}
                                    >
                                        <SparklesIcon
                                            aria-hidden="true"
                                            className="size-4"
                                        />
                                        <span className="grid">
                                            <span>
                                                Ask Ally: "{query.trim()}"
                                            </span>
                                            <span className="text-xs text-muted-foreground">
                                                Ally answers, or takes you to
                                                the right page
                                            </span>
                                        </span>
                                    </CommandItem>
                                </CommandGroup>
                            )}
                        </CommandList>
                    </Command>
                </DialogContent>
            </Dialog>
        </>
    );
}
