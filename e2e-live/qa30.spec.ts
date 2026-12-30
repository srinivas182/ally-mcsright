import { expect, test } from '@playwright/test';

import { APP, problemsIn, SHOTS, signIn, SITE } from './support';

/*
 * QA 30 Dec 2026 (Lakshmi, Broker Stories 0–11): the items that can be checked on the live site without leaving
 * anything behind. Each test is named by its ID; its screenshot goes in the retest report. Values that must be
 * refused are refused, so nothing is saved.
 */

const shot = (id: string) => `${SHOTS}/qa30-${id}.png`;

test.describe('website (visitor)', () => {
    test('B254: no made-up opening hours or owner notes on the website', async ({
        page,
    }) => {
        await page.goto(`${SITE}/contact`);
        const contact = await page.locator('body').innerText();
        expect(contact).not.toContain('Monday to Friday, 9am to 6pm');
        expect(contact).not.toContain(
            'Most messages are answered within the hour',
        );
        await page.screenshot({ path: shot('B254-contact'), fullPage: true });
        await page.goto(`${SITE}/about`);
        expect(await page.locator('body').innerText()).not.toContain(
            'Tell your story here',
        );
        await page.screenshot({ path: shot('B254-about'), fullPage: true });
    });

    test('B253: example agents are not counted as real agents', async ({
        page,
    }) => {
        await page.goto(`${SITE}/agents`);
        const text = await page.locator('body').innerText();
        if (text.includes('Example profile')) {
            expect(text).toContain("Our agents' pages are coming soon");
            expect(text).not.toMatch(/\d+ agents at /);
        }
        await page.screenshot({ path: shot('B253'), fullPage: true });
    });

    test('B172: the home value form takes half baths', async ({ page }) => {
        await page.goto(`${SITE}/home-value`);
        const baths = page.locator('input[name="baths"]').first();
        await expect(baths).toHaveAttribute('step', '0.5');
        await baths.fill('2.5');
        expect(
            await baths.evaluate((e) => (e as HTMLInputElement).validity.valid),
        ).toBe(true);
        await page.screenshot({ path: shot('B172') });
    });

    test('B255: the contact form keeps "I\'m looking to" after an error', async ({
        page,
    }) => {
        await page.goto(`${SITE}/contact`);
        const form = page.locator('form[action="/_lead"]').first();
        const intent = form.locator('select[name="intent"]');
        test.skip(
            (await intent.count()) === 0,
            'this contact form has no "I\'m looking to" choice',
        );
        await intent.selectOption('buy');
        await form
            .locator('[name="name"], [name="first_name"]')
            .first()
            .fill('Live Check');
        await form.locator('[name="email"]').fill('wrong@');
        await page.waitForTimeout(3500);
        await form.locator('button[type="submit"]').click();
        await page.waitForLoadState('networkidle');
        await expect(
            page
                .locator('form[action="/_lead"]')
                .first()
                .locator('select[name="intent"]'),
        ).toHaveValue('buy');
        await page.screenshot({ path: shot('B255'), fullPage: true });
    });
});

test.describe('broker (owner)', () => {
    test.beforeEach(async ({ page }) => {
        await signIn(page, 'owner');
    });

    test('B214 and B244: the menu says Funnels, and the price funnel promises asking prices', async ({
        page,
    }) => {
        await page.goto(`${APP}/funnels`);
        const text = await page.locator('body').innerText();
        expect(text).toContain('Funnels');
        expect(text).not.toContain('Landing pages');
        expect(text).not.toContain('What homes sold for nearby');
        expect(problemsIn(text)).toEqual([]);
        await page.screenshot({ path: shot('B214-B244'), fullPage: true });
    });

    test('B168: monthly content does not call sample figures real numbers', async ({
        page,
    }) => {
        await page.goto(`${APP}/outreach/content`);
        const text = await page.locator('body').innerText();
        expect(text).not.toContain("This month's real numbers");
        await page.screenshot({ path: shot('B168'), fullPage: true });
    });

    test('B174: market reports page opens cleanly', async ({ page }) => {
        await page.goto(`${APP}/outreach/market-reports`);
        expect(problemsIn(await page.locator('body').innerText())).toEqual([]);
        await page.screenshot({ path: shot('B174'), fullPage: true });
    });

    test('B251: texting registration marks a wrong state, ZIP and phone', async ({
        page,
    }) => {
        await page.goto(`${APP}/settings/texting`);
        const state = page.getByLabel('State (two letters)');
        test.skip(await state.isDisabled(), 'the registration is already sent');
        await state.fill('ZZ');
        await page.getByLabel('ZIP', { exact: true }).fill('abc');
        await page.getByLabel('Phone', { exact: true }).fill('123');
        await page
            .getByRole('button', { name: 'Save and finish later' })
            .click();
        await page.waitForLoadState('networkidle');
        const text = await page.locator('body').innerText();
        expect(text).toContain('State: the two letters of a US state');
        expect(text).toContain('ZIP: 5 digits');
        expect(text).toContain('Contact phone: a 10-digit US number');
        await page.screenshot({ path: shot('B251'), fullPage: true });
    });

    test('B231: a title company with a wrong email is refused with a reason', async ({
        page,
    }) => {
        await page.goto(`${APP}/settings/transactions`);
        await page.getByLabel('Title company name').fill('Live Check Title');
        await page.getByLabel('Title company email').fill('notanemail');
        await page.getByLabel('Title company phone').fill('7135550100');
        await page.getByRole('button', { name: 'Add', exact: true }).click();
        await page.waitForLoadState('networkidle');
        await expect(
            page.getByText('Check the email address').first(),
        ).toBeVisible();
        await page.screenshot({ path: shot('B231'), fullPage: true });
    });
});

test.describe('agent', () => {
    test.beforeEach(async ({ page }) => {
        await signIn(page, 'agent');
    });

    test('B204: agents are not offered pages they cannot open', async ({
        page,
    }) => {
        for (const path of ['/leads', '/deals', '/studio']) {
            await page.goto(`${APP}${path}`);
            const links = await page
                .locator('a')
                .evaluateAll((as) =>
                    as.map((a) => (a as HTMLAnchorElement).pathname),
                );
            expect(links, path).not.toContain('/leads/report');
            expect(links, path).not.toContain('/deals/mls-check');
            expect(links, path).not.toContain('/studio/review');
        }
        await page.screenshot({ path: shot('B204'), fullPage: true });
    });

    test('B215: a license from state ZZ is refused', async ({ page }) => {
        await page.goto(`${APP}/roster/me`);
        await page.getByLabel('State', { exact: true }).fill('ZZ');
        await page.getByLabel('Number', { exact: true }).fill('QA0590999');
        await page.getByLabel('Expires on').fill('2028-06-30');
        await page.getByLabel('Document').setInputFiles({
            name: 'license.pdf',
            mimeType: 'application/pdf',
            buffer: Buffer.from(
                '%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n',
            ),
        });
        await page.getByRole('button', { name: 'Send for approval' }).click();
        await page.waitForLoadState('networkidle');
        await expect(
            page.getByText('Choose the US state on your license').first(),
        ).toBeVisible();
        await page.screenshot({ path: shot('B215'), fullPage: true });
    });
});
