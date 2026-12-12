import { Link, usePage } from '@inertiajs/react';
import { ChevronDown } from 'lucide-react';
import { useLayoutEffect, useRef, useState } from 'react';

import { GuidePanel, useGuide } from '@/components/menu/guide-panel';
import { useCurrentMenu } from '@/components/menu/current-menu';
import { HQ_PREFIX } from '@/components/menu/guides';
import { HQ_PAGE_HINTS } from '@/components/menu/hq-guides';
import { AiMarker, PageTip } from '@/components/menu/page-hint';
import { PAGE_HINTS } from '@/components/menu/page-hints';
import { menuSections } from '@/components/menu/section-nav';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import type { ServerNavItem } from '@/types';

/** No page shows more than this many tabs in a row; the rest are under "More". */
const MAX_TABS = 7;

/** Owner's request (Dec 2026): menus that show only their everyday tabs in the row; the rest are under "More". */
const EVERYDAY_TABS: Record<string, number> = { CRM: 4 };

const tabClass = (active: boolean) =>
    `-mb-px shrink-0 border-b-[3px] px-3 py-3 text-[15px] font-medium whitespace-nowrap transition-colors ${
        active
            ? 'border-primary text-foreground'
            : 'border-transparent text-muted-foreground hover:text-foreground'
    }`;

function Badge({ n }: { n?: number }) {
    return (n ?? 0) > 0 ? (
        <span
            className="ml-1.5 rounded-full bg-amber-400 px-1.5 py-0.5 text-xs font-semibold text-amber-950"
            aria-label={`${n} waiting`}
        >
            {n}
        </span>
    ) : null;
}

function Tab({ item, active }: { item: ServerNavItem; active: boolean }) {
    return (
        <Link
            href={item.href}
            prefetch
            aria-current={active ? 'page' : undefined}
            className={tabClass(active)}
        >
            {item.title}
            <Badge n={item.badge} />
        </Link>
    );
}

/**
 * UX1: how many tabs fit in the row without scrolling; the rest go under "More" (no scrollbars anywhere). Measures the
 * tabs once in a hidden copy, then again whenever the row changes width.
 */
function useFit(count: number) {
    const row = useRef<HTMLDivElement>(null);
    const ruler = useRef<HTMLDivElement>(null);
    const [fit, setFit] = useState(Math.min(count, MAX_TABS));
    useLayoutEffect(() => {
        const el = row.current;
        const r = ruler.current;
        if (!el || !r) {
            return;
        }
        const measure = () => {
            const widths = [...r.children].map(
                (c) => c.getBoundingClientRect().width,
            );
            const more = widths.pop() ?? 90;
            const room = el.clientWidth;
            if (widths.reduce((a, b) => a + b, 0) <= room) {
                setFit(Math.min(widths.length, MAX_TABS));

                return;
            }
            let used = 0;
            let n = 0;
            for (const w of widths) {
                if (used + w + more > room) {
                    break;
                }
                used += w;
                n++;
            }
            setFit(Math.max(1, Math.min(n, MAX_TABS)));
        };
        measure();
        const watch = new ResizeObserver(measure);
        watch.observe(el);

        return () => watch.disconnect();
    }, [count]);

    return { row, ruler, fit };
}

/**
 * MN3: the tabs of the main menu the page belongs to, under the top bar: at most 7 in a row (the rest under More), a
 * second row of pages where the menu has sections (Accounting, Settings), and on the right the menu's guide button
 * ("Close more deals"), which opens its help panel.
 */
export function MenuTabs() {
    const { simple, tenant } = usePage().props;
    const { group, item } = useCurrentMenu();
    // HQ4: the HQ console has its own guides, tips and AI markers (keyed "HQ <menu>").
    const hq = tenant?.isHq === true;
    const menuKey = group ? (group.key ?? group.label) : null;
    const guide = useGuide(
        menuKey === null ? null : hq ? `${HQ_PREFIX}${menuKey}` : menuKey,
    );
    const [open, setOpen] = useState<boolean | null>(null);
    const [start, setStart] = useState<{ lesson?: string; calling?: boolean }>(
        {},
    );

    const sections = menuSections(group);
    const currentSection = item?.section ?? sections[0];
    const row =
        group === null
            ? []
            : sections.length > 0
              ? group.items.filter((i) => i.section === currentSection)
              : group.items;
    const { row: rowRef, ruler, fit } = useFit(row.length);

    // HQ1: HQ's main menus have tabs too.
    if (simple?.mode === 'simple' || group === null) {
        return null;
    }
    const limit = Math.min(fit, EVERYDAY_TABS[menuKey ?? ''] ?? fit);
    let shown = row.slice(0, limit);
    let more = row.slice(limit);
    // The tab you are on is always visible.
    if (item && more.includes(item)) {
        shown = [...row.slice(0, Math.max(0, limit - 1)), item];
        more = row.filter((i) => !shown.includes(i));
    }
    // Owner (Dec 2026): a "More" with one tab in it hides a page for nothing; show that tab instead.
    if (more.length === 1) {
        shown = row;
        more = [];
    }
    // QA3: the help panel no longer opens by itself; a dot on its button shows there is a guide not read yet.
    const panelOpen = open ?? false;
    const hint = item
        ? (hq ? HQ_PAGE_HINTS : PAGE_HINTS)[item.href]
        : undefined;

    return (
        <div className="border-b bg-background px-4 md:px-6">
            {sections.length > 0 && (
                <div
                    className="no-scrollbar flex gap-1 overflow-x-auto pt-2 lg:hidden"
                    role="tablist"
                    aria-label={`${group.label} sections`}
                >
                    {sections.map((s) => {
                        const first = group.items.find((i) => i.section === s);
                        const on = s === currentSection;

                        return first ? (
                            <Link
                                key={s}
                                href={first.href}
                                className={`shrink-0 rounded-full px-3 py-1.5 text-sm font-semibold ${
                                    on
                                        ? 'bg-primary/10 text-primary'
                                        : 'text-muted-foreground hover:text-foreground'
                                }`}
                            >
                                {s}
                            </Link>
                        ) : null;
                    })}
                </div>
            )}
            <div className="flex items-center gap-2">
                {/* UX1: on wide screens a menu with sections is the list on the left (SectionLayout). */}
                {sections.length > 0 && (
                    <div className="hidden min-h-12 flex-1 lg:block" />
                )}
                <nav
                    ref={rowRef}
                    className={`relative flex min-w-0 flex-1 items-center overflow-hidden ${sections.length > 0 ? 'lg:hidden' : ''}`}
                    aria-label={group.label}
                >
                    <div
                        ref={ruler}
                        aria-hidden="true"
                        className="pointer-events-none invisible absolute top-0 left-0 flex"
                    >
                        {row.map((i) => (
                            <span key={i.href} className={tabClass(false)}>
                                {i.title}
                                <Badge n={i.badge} />
                            </span>
                        ))}
                        <span className="flex shrink-0 items-center gap-1 px-3 py-3 text-[15px] font-medium">
                            More <ChevronDown className="size-4" />
                        </span>
                    </div>
                    {shown.map((i) => (
                        <Tab key={i.href} item={i} active={i === item} />
                    ))}
                    {more.length > 0 && (
                        <DropdownMenu>
                            <DropdownMenuTrigger className="flex shrink-0 items-center gap-1 px-3 py-3 text-[15px] font-medium text-muted-foreground hover:text-foreground">
                                More <ChevronDown className="size-4" />
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="start">
                                {more.map((i) => (
                                    <DropdownMenuItem key={i.href} asChild>
                                        <Link href={i.href}>{i.title}</Link>
                                    </DropdownMenuItem>
                                ))}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )}
                </nav>
                {hint?.ai && (
                    <AiMarker
                        hq={hq}
                        ai={hint.ai}
                        onWatch={() => {
                            setStart({ lesson: hint.ai?.lesson });
                            setOpen(true);
                        }}
                        onCall={() => {
                            setStart({ calling: true });
                            setOpen(true);
                        }}
                    />
                )}
                {guide.guide && (
                    <button
                        type="button"
                        onClick={() => {
                            setStart({});
                            setOpen(true);
                        }}
                        aria-label={guide.guide.title}
                        className="my-2 inline-flex shrink-0 items-center gap-2 rounded-full border border-primary/30 bg-primary/5 px-4 py-2 text-sm font-semibold text-primary-ink hover:bg-primary/10"
                    >
                        <span
                            aria-hidden="true"
                            className="relative grid size-5 place-items-center rounded-full bg-primary text-[11px] text-primary-foreground"
                        >
                            ?
                            {guide.autoOpen && (
                                <span className="absolute -top-0.5 -right-0.5 size-2 rounded-full bg-amber-500 ring-2 ring-background" />
                            )}
                        </span>
                        <span className="hidden sm:inline">
                            {guide.guide.title}
                        </span>
                    </button>
                )}
            </div>
            {hint?.tip && item && <PageTip id={item.href} text={hint.tip} />}
            {guide.guide && (
                <GuidePanel
                    guide={guide.guide}
                    menuKey={hq ? `${HQ_PREFIX}${menuKey}` : (menuKey ?? '')}
                    open={panelOpen}
                    start={start}
                    onOpenChange={(o) => {
                        setOpen(o);
                        if (!o) {
                            guide.markSeen();
                        }
                    }}
                />
            )}
        </div>
    );
}
