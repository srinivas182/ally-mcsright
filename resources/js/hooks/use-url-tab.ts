import { useState } from 'react';

/**
 * Dec 2026: a page's tabs can be opened from a link or the search box ("?tab=routes"). Starts on that tab when it is
 * one of the page's own, otherwise on the page's usual first tab.
 */
export function useUrlTab<T extends string>(
    fallback: T,
    allowed: readonly T[],
): [T, (value: string) => void] {
    const [tab, setTab] = useState<T>(() => {
        if (typeof window === 'undefined') {
            return fallback;
        }
        const asked = new URLSearchParams(window.location.search).get('tab');

        return asked !== null && (allowed as readonly string[]).includes(asked)
            ? (asked as T)
            : fallback;
    });

    return [tab, (value: string) => setTab(value as T)];
}
