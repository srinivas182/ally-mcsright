import { Link, router, usePage } from '@inertiajs/react';
import {
    FileCheck,
    LayoutGrid,
    MenuIcon,
    PlusIcon,
    UsersIcon,
} from 'lucide-react';
import { useEffect, useState } from 'react';

import { useCurrentMenu } from '@/components/menu/current-menu';
import { NavIcon } from '@/components/nav-icon';
import { useSidebar } from '@/components/ui/sidebar';
import { quickActionsFor } from '@/lib/quick-actions';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { cn } from '@/lib/utils';
import type { NavGroup } from '@/types';

/**
 * UX2 (owner's design, Dec 2026): a brokerage's phone bar: Home, CRM, Deals, one big "+ New" in the middle, and Menu,
 * which opens the same menu as on a computer. The only menu button on a phone, within thumb reach.
 */
function BrokeragePhoneBar() {
    const { navigation } = usePage().props;
    const { group } = useCurrentMenu();
    const { setOpenMobile } = useSidebar();
    const [adding, setAdding] = useState(false);
    // QA 19 Dec (Dinakar BUG-039): tapping a page in the menu opens it and closes the menu.
    useEffect(
        () =>
            router.on('navigate', () => {
                setOpenMobile(false);
                setAdding(false);
            }),
        [setOpenMobile],
    );
    const first = (key: string) =>
        navigation
            .find((g) => (g.key ?? g.label) === key)
            ?.items.find((i) => !i.more);
    const here = group?.key ?? group?.label ?? null;
    const tabs = [
        {
            key: 'Dashboard',
            label: 'Home',
            icon: LayoutGrid,
            item: first('Dashboard'),
        },
        { key: 'CRM', label: 'CRM', icon: UsersIcon, item: first('CRM') },
        {
            key: 'Transactions',
            label: 'Deals',
            icon: FileCheck,
            item: first('Transactions'),
        },
    ].filter((t) => t.item !== undefined);
    const actions = quickActionsFor(navigation, here);
    const tab = (t: (typeof tabs)[number]) => (
        <Link
            key={t.key}
            href={t.item?.href ?? '/'}
            aria-current={here === t.key ? 'page' : undefined}
            className={cn(
                'flex flex-col items-center gap-1 py-2 text-xs font-semibold text-muted-foreground',
                here === t.key && 'text-primary',
            )}
        >
            <t.icon aria-hidden="true" className="size-6" />
            <span>{t.label}</span>
        </Link>
    );

    return (
        <>
            <nav
                aria-label="Main"
                className="fixed inset-x-0 bottom-0 z-40 grid grid-cols-5 items-center border-t bg-background pb-[env(safe-area-inset-bottom)] md:hidden"
            >
                {tabs.slice(0, 3).map(tab)}
                {tabs.length < 3 &&
                    Array.from({ length: 3 - tabs.length }, (_, i) => (
                        <span key={`gap-${i}`} />
                    ))}
                <div className="flex justify-center">
                    <button
                        type="button"
                        onClick={() => setAdding(true)}
                        aria-label="New"
                        className="grid size-12 place-items-center rounded-2xl bg-primary text-primary-foreground shadow-md"
                    >
                        <PlusIcon aria-hidden="true" className="size-6" />
                    </button>
                </div>
                <button
                    type="button"
                    onClick={() => setOpenMobile(true)}
                    className="flex flex-col items-center gap-1 py-2 text-xs font-semibold text-muted-foreground"
                >
                    <MenuIcon aria-hidden="true" className="size-6" />
                    <span>Menu</span>
                </button>
            </nav>
            <Sheet open={adding} onOpenChange={setAdding}>
                <SheetContent
                    side="bottom"
                    className="max-h-[80vh] overflow-y-auto rounded-t-2xl"
                >
                    <SheetHeader>
                        <SheetTitle>New</SheetTitle>
                        <SheetDescription>
                            What do you want to start?
                        </SheetDescription>
                    </SheetHeader>
                    <div className="grid gap-1 px-4 pb-8">
                        {actions.length === 0 && (
                            <p className="py-4 text-muted-foreground">
                                Nothing to add from here yet.
                            </p>
                        )}
                        {actions.map((a) => (
                            <button
                                key={a.title}
                                type="button"
                                onClick={() => {
                                    setAdding(false);
                                    router.visit(a.href);
                                }}
                                className="flex h-14 items-center gap-3 rounded-xl px-3 text-left text-[16px] font-semibold hover:bg-muted"
                            >
                                <span className="grid size-9 place-items-center rounded-lg bg-primary/10 text-primary-ink">
                                    <PlusIcon
                                        aria-hidden="true"
                                        className="size-5"
                                    />
                                </span>
                                {a.title}
                            </button>
                        ))}
                    </div>
                </SheetContent>
            </Sheet>
        </>
    );
}

/**
 * Phone bottom bar: up to four main destinations plus "More" for everything else. UX2: a brokerage's bar is
 * BrokeragePhoneBar; HQ and the simple view keep this one.
 */
export function MobileNav() {
    const { navigation, tenant, simple } = usePage().props;
    if (!tenant?.isHq && simple?.mode !== 'simple') {
        return <BrokeragePhoneBar />;
    }

    return <ClassicMobileNav navigation={navigation} />;
}

function ClassicMobileNav({ navigation }: { navigation: NavGroup[] }) {
    const { isCurrentUrl } = useCurrentUrl();
    const [more, setMore] = useState(false);
    const main = navigation
        .flatMap((group) => group.items)
        .filter((item) => item.mobile)
        .slice(0, 4);

    return (
        <>
            <nav
                aria-label="Main"
                className="fixed inset-x-0 bottom-0 z-40 grid grid-cols-5 border-t bg-background pb-[env(safe-area-inset-bottom)] md:hidden"
            >
                {main.map((item) => (
                    <Link
                        key={item.href}
                        href={item.href}
                        aria-current={
                            isCurrentUrl(item.href) ? 'page' : undefined
                        }
                        className={cn(
                            'flex flex-col items-center gap-1 py-2 text-xs text-muted-foreground',
                            isCurrentUrl(item.href) && 'text-primary',
                        )}
                    >
                        <NavIcon name={item.icon} className="size-5" />
                        <span className="truncate">{item.title}</span>
                    </Link>
                ))}
                <button
                    type="button"
                    onClick={() => setMore(true)}
                    className="col-start-5 flex flex-col items-center gap-1 py-2 text-xs text-muted-foreground"
                >
                    <MenuIcon aria-hidden="true" className="size-5" />
                    <span>More</span>
                </button>
            </nav>
            <Sheet open={more} onOpenChange={setMore}>
                <SheetContent
                    side="bottom"
                    className="max-h-[80vh] overflow-y-auto"
                >
                    <SheetHeader>
                        <SheetTitle>Everything</SheetTitle>
                        <SheetDescription className="sr-only">
                            All pages you can use
                        </SheetDescription>
                    </SheetHeader>
                    <div className="grid gap-4 px-4 pb-6">
                        {navigation.map((group) => (
                            <div key={group.label} className="grid gap-1">
                                <p className="text-xs font-medium text-muted-foreground">
                                    {group.label}
                                </p>
                                {group.items.map((item) => (
                                    <Link
                                        key={item.href}
                                        href={item.href}
                                        onClick={() => setMore(false)}
                                        className="flex items-center gap-3 rounded-md px-2 py-2 hover:bg-muted"
                                    >
                                        <NavIcon
                                            name={item.icon}
                                            className="size-4"
                                        />
                                        {item.title}
                                    </Link>
                                ))}
                            </div>
                        ))}
                    </div>
                </SheetContent>
            </Sheet>
        </>
    );
}
