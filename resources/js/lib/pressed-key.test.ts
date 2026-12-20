import { describe, expect, it } from 'vite-plus/test';

import { pressedKey } from './pressed-key';

describe('pressedKey', () => {
    it('gives the key in lower case', () => {
        expect(pressedKey(new KeyboardEvent('keydown', { key: 'K' }))).toBe(
            'k',
        );
    });

    it("gives '' for the key-less keydown that browser autofill sends", () => {
        expect(pressedKey(new Event('keydown') as KeyboardEvent)).toBe('');
    });
});
