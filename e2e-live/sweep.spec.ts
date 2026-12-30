import { expect, test, type Page } from '@playwright/test';

import { APP, problemsIn, SHOTS, shotName, signIn } from './support';

/*
 * Every page in the menu, as the owner and as an agent, on rightally.app: it opens (no error page), and shows no
 * 2026-12-28 dates, no "null"/"undefined" and no +17135550133 phones. A screenshot of each is kept for the PDFs.
 */
async function menuLinks(page: Page): Promise<string[]> {
    const hrefs = await page
        .locator('[data-sidebar] a[href^="/"], nav a[href^="/"]')
        .evaluateAll((as) => as.map((a) => a.getAttribute('href') ?? ''));
    const skip = /^\/(logout|log-out)|\.(csv|pdf|ics|zip)$|\/export|\/download/;

    return [
        ...new Set(
            hrefs.map((h) => h.split('#')[0]).filter((h) => h && !skip.test(h)),
        ),
    ];
}

for (const who of ['owner', 'agent'] as const) {
    test(`every menu page opens cleanly for the ${who}`, async ({ page }) => {
        await signIn(page, who);
        const links = await menuLinks(page);
        expect(links.length, 'menu links found').toBeGreaterThan(5);
        const problems: string[] = [];
        for (const path of links) {
            const response = await page.goto(`${APP}${path}`);
            await page.waitForLoadState('networkidle').catch(() => undefined);
            const status = response?.status() ?? 0;
            if (status >= 500)
                problems.push(`${path}: the page failed (${status})`);
            if (/\/login/.test(page.url()))
                problems.push(`${path}: sent back to the sign-in page`);
            for (const p of problemsIn(await page.locator('body').innerText()))
                problems.push(`${path}: ${p}`);
            await page.screenshot({
                path: `${SHOTS}/${shotName(who, path)}`,
                fullPage: false,
            });
        }
        console.log(`${who}: ${links.length} pages checked`);
        expect(problems, problems.join('\n')).toEqual([]);
    });
}
