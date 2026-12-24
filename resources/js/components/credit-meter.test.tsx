import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vite-plus/test';

import { CreditMeter, isCreditMeter } from '@/components/credit-meter';

let props: Record<string, unknown> = {};
vi.mock('@inertiajs/react', () => ({
    Link: ({ children, ...rest }: { children: React.ReactNode }) => (
        <a {...rest}>{children}</a>
    ),
    usePage: () => ({ props }),
}));
vi.mock('@/components/ui/sidebar', () => ({
    SidebarMenu: ({ children }: { children: React.ReactNode }) => (
        <ul>{children}</ul>
    ),
    SidebarMenuItem: ({ children }: { children: React.ReactNode }) => (
        <li>{children}</li>
    ),
    SidebarMenuButton: ({ children }: { children: React.ReactNode }) => (
        <>{children}</>
    ),
    useSidebar: () => ({ state: 'expanded' }),
}));

const meter = {
    available: 60,
    total: 100,
    used: 40,
    scope: 'brokerage' as const,
    period: '2026-12',
    enforced: true,
};

describe('CreditMeter (WT-DPCWZF)', () => {
    it('shows the credits left this month', () => {
        props = { credits: meter };
        render(<CreditMeter />);
        expect(
            screen.getByLabelText(
                '60 of 100 RightAlly credits left this month',
            ),
        ).toBeTruthy();
    });

    it("stays hidden, without crashing, when a page sends its own 'credits'", () => {
        // /compensation/credits sends a list of agent credits; other pages send a number or prices.
        for (const own of [
            [{ ulid: '01J', agent: 'Ann Lee', amount_cents: 500 }],
            [],
            3,
            { attom: 1, batchdata: 2 },
        ]) {
            props = { credits: own };
            const { container, unmount } = render(<CreditMeter />);
            expect(container.innerHTML).toBe('');
            unmount();
        }
    });

    it('knows the meter from anything else', () => {
        expect(isCreditMeter(meter)).toBe(true);
        expect(isCreditMeter(null)).toBe(false);
        expect(isCreditMeter([])).toBe(false);
        expect(isCreditMeter({ first_credits: 500 })).toBe(false);
    });
});
