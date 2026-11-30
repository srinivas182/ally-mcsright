import { Link, usePage } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import type { ReactNode } from 'react';

import { useCurrentMenu } from '@/components/menu/current-menu';
import type { NavGroup } from '@/types';

/** UX1: the sections of a main menu that has them (Settings, Accounting), in their order. */
export function menuSections(group: NavGroup | null): string[] {
    return group === null
        ? []
        : ([
              ...new Set(group.items.map((i) => i.section).filter(Boolean)),
          ] as string[]);
}

/**
 * UX1: on a wide screen, a menu with sections (Settings, Accounting) is one list on the left, like most business
 * software's settings: each section's name with its pages under it, the open page marked. It replaces the two rows of
 * tabs. On phones and small screens the tabs stay (MenuTabs), with no scrollbars.
 */
export function SectionLayout({ children }: { children: ReactNode }) {
    const { simple } = usePage().props;
    const { group, item } = useCurrentMenu();
    const sections = menuSections(group);
    if (simple?.mode === 'simple' || group === null || sections.length === 0) {
        return <>{children}</>;
    }
    const current = item?.section ?? sections[0];

    return (
        <div className="lg:flex lg:min-h-[calc(100vh-8rem)] lg:items-start">
            <nav
                aria-label={group.label}
                className="no-scrollbar sticky top-0 hidden max-h-screen w-64 shrink-0 self-stretch overflow-y-auto border-r px-3 py-5 lg:block"
            >
                <p className="px-3 pb-3 text-lg font-semibold">{group.label}</p>
                <ul className="grid gap-4">
                    {sections.map((s) => {
                        const pages = group.items.filter(
                            (i) => i.section === s,
                        );
                        const open = s === current;

                        return (
                            <li key={s}>
                                {open ? (
                                    <p className="px-3 pb-1 text-sm font-semibold text-foreground">
                                        {s}
                                    </p>
                                ) : (
                                    <Link
                                        href={pages[0]?.href ?? '#'}
                                        className="flex items-center justify-between rounded-md px-3 py-1 text-sm font-semibold text-muted-foreground hover:bg-muted hover:text-foreground"
                                    >
                                        {s}
                                        <ChevronRight
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                    </Link>
                                )}
                                {open && (
                                    <ul className="grid gap-0.5">
                                        {pages.map((p) => {
                                            const on = p === item;

                                            return (
                                                <li key={p.href}>
                                                    <Link
                                                        href={p.href}
                                                        prefetch
                                                        aria-current={
                                                            on
                                                                ? 'page'
                                                                : undefined
                                                        }
                                                        className={`flex items-center justify-between rounded-md border-l-[3px] px-3 py-2 text-[15px] ${
                                                            on
                                                                ? 'border-primary bg-primary/10 font-semibold text-foreground'
                                                                : 'border-transparent text-muted-foreground hover:bg-muted hover:text-foreground'
                                                        }`}
                                                    >
                                                        {p.title}
                                                        {(p.badge ?? 0) > 0 && (
                                                            <span
                                                                className="rounded-full bg-amber-400 px-1.5 py-0.5 text-xs font-semibold text-amber-950"
                                                                aria-label={`${p.badge} waiting`}
                                                            >
                                                                {p.badge}
                                                            </span>
                                                        )}
                                                    </Link>
                                                </li>
                                            );
                                        })}
                                    </ul>
                                )}
                            </li>
                        );
                    })}
                </ul>
            </nav>
            <div className="min-w-0 flex-1">{children}</div>
        </div>
    );
}
