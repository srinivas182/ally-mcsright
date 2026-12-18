import { Link } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useMemo, useState } from 'react';

import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import type { NavGroup } from '@/types';

type Row = { title: string; href: string; about?: string };

/**
 * UX2: everything under a main menu's "More…": the pages that do not always show, grouped, then the pages that open
 * from inside each page. Each says in one line what it is for, and a search box finds one by name or by what it does.
 */
export function moreRows(group: NavGroup): { name: string; rows: Row[] }[] {
    const groups = new Map<string, Row[]>();
    for (const item of group.items) {
        if (item.more) {
            groups.set(item.more, [
                ...(groups.get(item.more) ?? []),
                { title: item.title, href: item.href, about: item.about },
            ]);
        }
    }
    for (const item of group.items) {
        if (item.inside && item.inside.length > 0) {
            groups.set(`Inside ${item.title}`, item.inside);
        }
    }

    return [...groups.entries()].map(([name, rows]) => ({ name, rows }));
}

/** UX2: how many pages "More…" holds (shown beside it in the menu). */
export function moreCount(group: NavGroup): number {
    return moreRows(group).reduce((n, g) => n + g.rows.length, 0);
}

export function MorePanel({
    group,
    open,
    onOpenChange,
}: {
    group: NavGroup | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const [query, setQuery] = useState('');
    const sections = useMemo(() => {
        if (group === null) {
            return [];
        }
        const q = query.trim().toLowerCase();

        return moreRows(group)
            .map((s) => ({
                ...s,
                rows: s.rows.filter(
                    (r) =>
                        q === '' ||
                        r.title.toLowerCase().includes(q) ||
                        (r.about ?? '').toLowerCase().includes(q),
                ),
            }))
            .filter((s) => s.rows.length > 0);
    }, [group, query]);

    if (group === null) {
        return null;
    }

    return (
        <Sheet
            open={open}
            onOpenChange={(o) => {
                onOpenChange(o);
                if (!o) {
                    setQuery('');
                }
            }}
        >
            <SheetContent
                side="left"
                className="w-[min(92vw,380px)] gap-0 overflow-y-auto p-0 sm:max-w-[380px]"
            >
                <SheetHeader className="px-5 pt-5 pb-3">
                    <SheetTitle className="text-xl">
                        More in {group.label}
                    </SheetTitle>
                    <SheetDescription>
                        Pages you use less often
                    </SheetDescription>
                    <label className="mt-3 flex h-11 items-center gap-2 rounded-lg border bg-background px-3 text-muted-foreground focus-within:ring-2 focus-within:ring-ring">
                        <Search className="size-4" aria-hidden="true" />
                        <span className="sr-only">Search these pages</span>
                        <input
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder="Search these pages"
                            className="h-full flex-1 bg-transparent text-[15px] text-foreground outline-none placeholder:text-muted-foreground focus-visible:outline-none"
                        />
                    </label>
                </SheetHeader>
                <div className="px-3 pb-6">
                    {sections.length === 0 && (
                        <p className="px-2 py-6 text-[15px] text-muted-foreground">
                            Nothing here matches "{query}". Try the search at
                            the top of the page.
                        </p>
                    )}
                    {sections.map((s) => (
                        <section key={s.name} className="mt-3">
                            <h3 className="px-2 pb-1 text-[13px] font-semibold text-muted-foreground">
                                {s.name}
                            </h3>
                            <ul>
                                {s.rows.map((r) => (
                                    <li key={r.href}>
                                        <Link
                                            href={r.href}
                                            onClick={() => onOpenChange(false)}
                                            className="block rounded-lg px-2 py-2 hover:bg-muted focus-visible:bg-muted focus-visible:outline-none"
                                        >
                                            <span className="block text-[15px] font-semibold text-foreground">
                                                {r.title}
                                            </span>
                                            {r.about && (
                                                <span className="block text-sm text-muted-foreground">
                                                    {r.about}
                                                </span>
                                            )}
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    ))}
                </div>
            </SheetContent>
        </Sheet>
    );
}
