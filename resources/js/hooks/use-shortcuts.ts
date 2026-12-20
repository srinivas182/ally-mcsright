import { useEffect } from 'react';
import { pressedKey } from '@/lib/pressed-key';

/** True while the person is typing (a field, a text area, an editor), when single-key shortcuts must not fire. */
function typing(target: EventTarget | null): boolean {
    if (!(target instanceof HTMLElement)) return false;
    const el = target;
    const tag = el.tagName;

    return (
        tag === 'INPUT' ||
        tag === 'TEXTAREA' ||
        tag === 'SELECT' ||
        el.isContentEditable ||
        el.closest('[role="dialog"]') !== null
    );
}

/**
 * Dec 2026: single-key shortcuts for fast desk users (N note, C call, J/K up and down a list…). Off while typing or
 * with Ctrl, Cmd or Alt held, so they never get in the way.
 */
export function useShortcuts(keys: Record<string, () => void>): void {
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (e.ctrlKey || e.metaKey || e.altKey || typing(e.target)) return;
            const run = keys[pressedKey(e)];
            if (run) {
                e.preventDefault();
                run();
            }
        };
        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [keys]);
}
