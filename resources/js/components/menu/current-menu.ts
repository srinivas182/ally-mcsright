import { usePage } from '@inertiajs/react';

import type { NavGroup, ServerNavItem } from '@/types';

/** MN3: a main menu's icon, by its English name. */
export const MENU_ICONS: Record<string, string> = {
    Dashboard: 'layout-grid',
    CRM: 'users',
    Listings: 'house',
    Transactions: 'briefcase',
    // UX2: the new main menus.
    Team: 'id-card',
    Money: 'wallet',
    Marketing: 'megaphone',
    'Website & IDX': 'globe',
    Agents: 'id-card',
    Commissions: 'coins',
    'My commissions': 'wallet',
    Accounting: 'landmark',
    Reports: 'chart-column',
    Training: 'book-open',
    Settings: 'toggle-right',
    // HQ1: the HQ console's main menus.
    Today: 'layout-grid',
    Customers: 'building-2',
    Support: 'life-buoy',
    Billing: 'badge-dollar-sign',
    'Websites and MLS': 'house',
    Movewise: 'truck',
    Products: 'blocks',
    AI: 'sparkles',
    Connections: 'plug',
    System: 'shield',
};

function path(url: string): string {
    try {
        return new URL(url, 'http://x').pathname;
    } catch {
        return url;
    }
}

/**
 * MN3: the main menu (and its page) for the page being shown: the page whose address is the longest match for the
 * page's address, so a transaction's own page still shows under Transactions. UX2: a page that opens from inside
 * another (Lead pond inside Leads) shows under that page, and is returned as `inside`.
 */
export function useCurrentMenu(): {
    group: NavGroup | null;
    item: ServerNavItem | null;
    inside: { title: string; href: string; about: string } | null;
} {
    const { navigation, url } = usePage().props as unknown as {
        navigation: NavGroup[];
        url?: string;
    };
    const here = path(usePage().url);
    const matches = (p: string) =>
        here === p || (p !== '/' && here.startsWith(`${p}/`));
    let best: {
        group: NavGroup;
        item: ServerNavItem;
        inside: { title: string; href: string; about: string } | null;
        length: number;
    } | null = null;
    for (const group of navigation ?? []) {
        for (const item of group.items) {
            const p = path(item.href);
            if (matches(p) && (best === null || p.length > best.length)) {
                best = { group, item, inside: null, length: p.length };
            }
            for (const page of item.inside ?? []) {
                // QA 30 Dec (B223): a link to a section of another page (My website#business-card) is not that page.
                if (page.href.includes('#')) continue;
                const q = path(page.href);
                if (matches(q) && (best === null || q.length > best.length)) {
                    best = { group, item, inside: page, length: q.length };
                }
            }
        }
    }
    void url;

    return {
        group: best?.group ?? null,
        item: best?.item ?? null,
        inside: best?.inside ?? null,
    };
}
