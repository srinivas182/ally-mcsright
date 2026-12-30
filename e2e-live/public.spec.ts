import { expect, test } from '@playwright/test';

import { HQ, problemsIn, SHOTS, SITE } from './support';

/* What visitors see, no sign-in: the app answers, and the website's forms refuse bad details in plain words. */
test('the app answers', async ({ request }) => {
    expect((await request.get(`${HQ}/up`)).status()).toBe(200);
});

test('the website home and contact page open cleanly @phone', async ({
    page,
}, info) => {
    for (const path of ['/', '/contact']) {
        const response = await page.goto(`${SITE}${path}`);
        expect(response?.status(), path).toBeLessThan(400);
        expect(
            problemsIn(await page.locator('body').innerText()),
            path,
        ).toEqual([]);
        await page.screenshot({
            path: `${SHOTS}/site-${info.project.name}-${path === '/' ? 'home' : 'contact'}.png`,
        });
    }
});

test('the contact form refuses a bad email and phone in plain words and keeps the details (QA N014)', async ({
    page,
}) => {
    await page.goto(`${SITE}/contact`);
    const form = page.locator('form[action="/_lead"]').first();
    await form
        .locator('[name="name"], [name="first_name"]')
        .first()
        .fill('Live Check');
    await form.locator('[name="email"]').fill('dyruv@');
    await form.locator('[name="phone"]').fill('1234567890123456789012');
    await page.waitForTimeout(3500); // a person takes a few seconds; quicker sends are asked to send again
    await form.locator('button[type="submit"]').click();
    await page.waitForLoadState('networkidle');
    const text = await page.locator('body').innerText();
    expect(text).not.toMatch(/Thank you/i);
    expect(text).toMatch(/email address|phone number/i);
    await expect(form.locator('[name="email"]')).toHaveValue('dyruv@');
    await page.screenshot({
        path: `${SHOTS}/site-contact-refused.png`,
        fullPage: true,
    });
});
