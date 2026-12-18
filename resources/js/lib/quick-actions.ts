import type { NavGroup } from '@/types';

export type QuickAction = {
    title: string;
    href: string;
    /** The page this action belongs to: shown only when that page is in the person's menu. */
    page: string;
    /** The main menu it belongs to, so "+ New" puts the page's own actions first. */
    menu: string;
    words: string;
};

/** UX2: things to start from search and from the phone's "+ New" button. */
export const QUICK_ACTIONS: QuickAction[] = [
    {
        title: 'Add a contact',
        href: '/contacts',
        page: '/contacts',
        menu: 'CRM',
        words: 'add new contact person client',
    },
    {
        title: 'Add a lead',
        href: '/leads',
        page: '/leads',
        menu: 'CRM',
        words: 'add new lead enquiry assign',
    },
    {
        title: 'Start a deal',
        href: '/deals',
        page: '/deals',
        menu: 'Transactions',
        words: 'start new deal transaction offer contract',
    },
    {
        title: 'Add a task',
        href: '/tasks',
        page: '/tasks',
        menu: 'Dashboard',
        words: 'add new task todo reminder',
    },
    {
        title: 'Book a showing',
        href: '/appointments',
        page: '/appointments',
        menu: 'CRM',
        words: 'book showing appointment meeting calendar',
    },
    {
        title: 'Make a design',
        href: '/studio/create',
        page: '/studio',
        menu: 'Marketing',
        words: 'make new design flyer graphic post',
    },
    {
        title: 'New automation',
        href: '/automations/new',
        page: '/automations',
        menu: 'Marketing',
        words: 'new automation follow up drip',
    },
    {
        title: 'New ad',
        href: '/ads/new',
        page: '/ads',
        menu: 'Marketing',
        words: 'new ad advert facebook google',
    },
    {
        title: 'Write a blog post',
        href: '/settings/website/blog/new',
        page: '/settings/website/blog',
        menu: 'Website & IDX',
        words: 'write new blog post article',
    },
];

/** The actions this person can use, the given menu's first. */
export function quickActionsFor(
    navigation: NavGroup[],
    menu: string | null,
): QuickAction[] {
    const mine = new Set(navigation.flatMap((g) => g.items.map((i) => i.href)));
    const usable = QUICK_ACTIONS.filter((a) => mine.has(a.page));

    return [
        ...usable.filter((a) => a.menu === menu),
        ...usable.filter((a) => a.menu !== menu),
    ];
}
