import { usePage } from '@inertiajs/react';
import { MessageCircle, Mic, Search } from 'lucide-react';

import { useSidebar } from '@/components/ui/sidebar';

/**
 * UX2 (owner's design, Dec 2026): on a phone, Ally sits in the top bar (nothing floats over the page) and the menu
 * opens with search at the top. Brokerages only; HQ keeps its own phone layout.
 */
export function PhoneAllyButton() {
    const { tenant } = usePage().props;
    if (tenant?.isHq !== false) {
        return null;
    }

    return (
        <button
            type="button"
            onClick={() => window.dispatchEvent(new Event('assistant:open'))}
            aria-label="Ask Ally"
            className="grid size-11 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary-ink md:hidden"
        >
            <MessageCircle aria-hidden="true" className="size-5" />
        </button>
    );
}

export function PhoneSearch() {
    const { tenant } = usePage().props;
    const { isMobile, setOpenMobile } = useSidebar();
    if (!isMobile || tenant?.isHq !== false) {
        return null;
    }
    const open = (listen: boolean) => {
        setOpenMobile(false);
        window.dispatchEvent(
            new Event(listen ? 'assistant:listen' : 'search:open'),
        );
    };

    return (
        <div className="flex items-center gap-2 px-3 pt-1 pb-2">
            <button
                type="button"
                onClick={() => open(false)}
                className="flex h-11 flex-1 items-center gap-2 rounded-xl bg-sidebar-accent px-3 text-left text-[15px] text-sidebar-foreground/70"
            >
                <Search aria-hidden="true" className="size-5" />
                Search or say a page
            </button>
            <button
                type="button"
                onClick={() => open(true)}
                aria-label="Speak to Ally"
                className="grid size-11 place-items-center rounded-full bg-sidebar-accent text-sidebar-foreground"
            >
                <Mic aria-hidden="true" className="size-5" />
            </button>
        </div>
    );
}
