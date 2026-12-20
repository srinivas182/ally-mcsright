import { render } from '@testing-library/react';
import { describe, expect, it, vi } from 'vite-plus/test';

import { useShortcuts } from './use-shortcuts';

function Probe({ keys }: { keys: Record<string, () => void> }) {
    useShortcuts(keys);

    return <input aria-label="box" />;
}

describe('useShortcuts', () => {
    it('runs a single-key shortcut, but never while typing or with Ctrl held', () => {
        const n = vi.fn();
        const { getByLabelText } = render(<Probe keys={{ n }} />);
        window.dispatchEvent(new KeyboardEvent('keydown', { key: 'n' }));
        expect(n).toHaveBeenCalledTimes(1);
        window.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'n', ctrlKey: true }),
        );
        expect(n).toHaveBeenCalledTimes(1);
        getByLabelText('box').dispatchEvent(
            new KeyboardEvent('keydown', { key: 'n', bubbles: true }),
        );
        expect(n).toHaveBeenCalledTimes(1);
    });
});

describe('useShortcuts with a key-less keydown (WT-3PV26W, WT-WZ3EFM)', () => {
    it('ignores the key-less keydown that browser autofill sends, instead of crashing the page', () => {
        const errors: unknown[] = [];
        const onError = (event: ErrorEvent) => {
            errors.push(event.error);
            event.preventDefault();
        };
        window.addEventListener('error', onError);
        const n = vi.fn();
        render(<Probe keys={{ n }} />);
        // Chrome's autofill and some password managers send a plain "keydown" Event with no key at all.
        window.dispatchEvent(new Event('keydown'));
        window.removeEventListener('error', onError);
        expect(errors).toEqual([]);
        expect(n).not.toHaveBeenCalled();
    });
});
