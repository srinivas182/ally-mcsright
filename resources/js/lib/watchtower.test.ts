import { describe, expect, it } from 'vitest';

import { isConnectionDrop, pagePattern } from './watchtower';

describe('pagePattern', () => {
    it('takes ids out of the address', () => {
        expect(
            pagePattern('/contacts/123/deals/01J0ABCDEFGHJKMNPQRSTVWXYZ'),
        ).toBe('/contacts/{id}/deals/{id}');
        expect(pagePattern('/settings/blog-writer')).toBe(
            '/settings/blog-writer',
        );
    });
});

describe('isConnectionDrop', () => {
    it('treats a lost connection as not our problem (WT-A6FKQZ)', () => {
        expect(
            isConnectionDrop(
                'HttpNetworkError: Network error (/leads/settings)\n    at r.onerror (/build/assets/dist.js:2:2058)',
            ),
        ).toBe(true);
        expect(
            isConnectionDrop('HttpCancelledError: Request was cancelled'),
        ).toBe(true);
    });

    it('still reports real crashes', () => {
        expect(
            isConnectionDrop(
                "TypeError: Cannot read properties of undefined (reading 'x')\n    at a (/build/assets/app.js:7:1)",
            ),
        ).toBe(false);
        expect(isConnectionDrop(undefined)).toBe(false);
    });
});
