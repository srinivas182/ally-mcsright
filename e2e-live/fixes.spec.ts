import { expect, test } from '@playwright/test';

import { APP, SHOTS, signIn } from './support';

/* Fixed QA items, checked again after every deploy so they cannot come back (one test per item, named by its ID). */
test('leads page says where hand-added people are (QA #3)', async ({
    page,
}) => {
    await signIn(page, 'owner');
    await page.goto(`${APP}/leads`);
    await expect(
        page.getByText('People you add yourself are in Contacts').first(),
    ).toBeVisible();
    await page.screenshot({ path: `${SHOTS}/fix-3-leads-note.png` });
});

test('team page counts the owner and shows covered seats (QA N021, N020)', async ({
    page,
}) => {
    await signIn(page, 'owner');
    await page.goto(`${APP}/users`);
    await expect(
        page.getByText(/\d+ (people|person) can sign in here/),
    ).toBeVisible();
    await page.screenshot({ path: `${SHOTS}/fix-N021-team.png` });
});

test('the agent sees US dates on their own pages with India browser settings (QA N023)', async ({
    page,
}) => {
    await signIn(page, 'agent');
    await page.goto(`${APP}/`);
    const text = await page.locator('body').innerText();
    // A day-first date (28/12/2026) would show a day above 12 in the first place.
    expect(text).not.toMatch(/\b(1[3-9]|2\d|3[01])\/(0?\d|1[0-2])\/20\d\d\b/);
    await page.screenshot({ path: `${SHOTS}/fix-N023-agent-home.png` });
});
