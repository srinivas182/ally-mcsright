import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { useState, useSyncExternalStore } from 'react';

import { MENU_ICONS, useCurrentMenu } from '@/components/menu/current-menu';
import { MorePanel, moreCount } from '@/components/menu/more-panel';
import { NavIcon } from '@/components/nav-icon';
import {
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import type { NavGroup } from '@/types';

/**
 * UX2 (owner's design, Dec 2026): a brokerage's left menu. Each main menu opens in place to show its everyday pages,
 * one main menu open at a time; "More…" at the end opens a panel with the rest, each with a line on what it is for.
 * The menu of the page you are on is open when the page loads.
 */

// One open main menu, shared by the main menus and Settings at the bottom. null = the page's own menu.
let picked: string | null | undefined;
const listeners = new Set<() => void>();
const store = {
    get: () => picked,
    set: (key: string | null | undefined) => {
        picked = key;
        listeners.forEach((l) => l());
    },
    subscribe: (l: () => void) => {
        listeners.add(l);

        return () => listeners.delete(l);
    },
};

function useOpenMenu(): [string | null, (key: string | null) => void] {
    const { group } = useCurrentMenu();
    const chosen = useSyncExternalStore(store.subscribe, store.get, store.get);
    const here = group ? (group.key ?? group.label) : null;

    return [chosen === undefined ? here : chosen, (k) => store.set(k)];
}

function Waiting({ n }: { n: number }) {
    return n > 0 ? (
        <span
            className="ml-auto grid h-[22px] min-w-[22px] place-items-center rounded-full bg-primary px-1.5 text-xs font-bold text-primary-foreground group-data-[menu=dark]/sidebar:bg-white group-data-[menu=dark]/sidebar:text-sidebar"
            aria-label={`${n} waiting`}
        >
            {n}
        </span>
    ) : null;
}

/** The number beside a main menu: what waits on its pages (new leads, files to review…). */
function waitingIn(group: NavGroup): number {
    return group.items.reduce((n, i) => n + (i.badge ?? 0), 0);
}

export function MainMenu({ group }: { group: NavGroup }) {
    const { item } = useCurrentMenu();
    const [open, setOpen] = useOpenMenu();
    const [more, setMore] = useState(false);
    const key = group.key ?? group.label;
    const isOpen = open === key;
    const shown = group.items.filter((i) => !i.more);
    const extra = moreCount(group);
    const id = `menu-${key.replace(/\W+/g, '-').toLowerCase()}`;
    const onMore = item !== null && group.items.includes(item) && !!item.more;

    return (
        <SidebarMenuItem>
            <SidebarMenuButton
                type="button"
                aria-expanded={isOpen}
                aria-controls={id}
                onClick={() => setOpen(isOpen ? '' : key)}
                className="h-11 text-[15px] font-medium"
            >
                <NavIcon name={MENU_ICONS[key] ?? group.items[0].icon} />
                <span>{group.label}</span>
                {!isOpen && <Waiting n={waitingIn(group)} />}
                <ChevronRight
                    aria-hidden="true"
                    className={`size-4 shrink-0 opacity-60 transition-transform ${isOpen ? 'rotate-90' : ''} ${!isOpen && waitingIn(group) > 0 ? '' : 'ml-auto'}`}
                />
            </SidebarMenuButton>
            {isOpen && (
                <ul
                    id={id}
                    className="mt-0.5 mb-1.5 ml-[1.15rem] grid gap-0.5 border-l border-sidebar-border pl-2"
                >
                    {shown.map((i) => (
                        <SidebarMenuItem key={i.href}>
                            <SidebarMenuButton
                                asChild
                                isActive={i === item}
                                className="h-10 text-[15px]"
                            >
                                <Link href={i.href} prefetch>
                                    <span>{i.title}</span>
                                    <Waiting n={i.badge ?? 0} />
                                </Link>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    ))}
                    {extra > 0 && (
                        <SidebarMenuItem>
                            <SidebarMenuButton
                                type="button"
                                isActive={onMore}
                                onClick={() => setMore(true)}
                                className="h-10 text-[15px]"
                                aria-haspopup="dialog"
                            >
                                <span>More…</span>
                                <span className="ml-auto text-xs text-sidebar-foreground/60">
                                    {extra}
                                </span>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    )}
                </ul>
            )}
            <MorePanel group={group} open={more} onOpenChange={setMore} />
        </SidebarMenuItem>
    );
}

/** UX2: the brokerage's main menus, Settings left out (it sits at the bottom). */
export function MainMenus({ navigation }: { navigation: NavGroup[] }) {
    return (
        <SidebarMenu className="gap-0.5">
            {navigation
                .filter(
                    (g) =>
                        g.items.length > 0 && (g.key ?? g.label) !== 'Settings',
                )
                .map((group) => (
                    <MainMenu key={group.key ?? group.label} group={group} />
                ))}
        </SidebarMenu>
    );
}
