import { describe, expect, it } from 'vitest';

import { asDay, formatDay, formatMoment } from './dates';

describe('asDay', () => {
    it('keeps a bare calendar day on that day in local time', () => {
        const d = asDay('2026-12-29');
        expect([d.getFullYear(), d.getMonth() + 1, d.getDate()]).toEqual([
            2026, 12, 29,
        ]);
    });

    it('leaves full timestamps alone', () => {
        expect(asDay('2026-12-29T15:00:00Z').toISOString()).toBe(
            '2026-12-29T15:00:00.000Z',
        );
    });

    it('formats with the given options', () => {
        expect(
            formatDay('2027-02-05', {
                month: 'short',
                day: 'numeric',
                year: 'numeric',
            }),
        ).toContain('2027');
    });
});

describe('formatMoment', () => {
    it('reads database times as UTC', () => {
        expect(formatMoment('2026-12-24 18:53:50')).toBe(
            new Date('2026-12-24T18:53:50Z').toLocaleString(undefined, {
                month: 'short',
                day: 'numeric',
                year: 'numeric',
                hour: 'numeric',
                minute: '2-digit',
            }),
        );
    });
});
