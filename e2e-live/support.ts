import { createHmac } from 'node:crypto';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

import { expect, type Page } from '@playwright/test';

/* Live checks: addresses and this run's sign-in come from the workflow (never stored anywhere). */
export const APP = process.env.QA_APP_URL ?? 'https://qa-realty.rightally.app';
export const SITE =
    process.env.QA_SITE_URL ?? 'https://qa-realty.rightally.site';
export const HQ = process.env.QA_HQ_URL ?? 'https://app.rightally.app';
const PASSWORD = process.env.QA_PASSWORD ?? '';
const TOTP_SECRET = process.env.QA_TOTP_SECRET ?? '';
export const SHOTS = join(process.cwd(), 'test-results', 'live-shots');
mkdirSync(SHOTS, { recursive: true });

export const PEOPLE = {
    owner: 'qa-owner@example.test',
    agent: 'qa-agent@example.test',
} as const;

/** The six-digit code an authenticator app would show now (RFC 6238, 30-second steps, SHA-1). */
export function totp(secret = TOTP_SECRET, at = Date.now()): string {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    let bits = '';
    for (const c of secret.replace(/=+$/, '')) {
        bits += alphabet.indexOf(c).toString(2).padStart(5, '0');
    }
    const key = Buffer.from(bits.match(/.{8}/g)!.map((b) => parseInt(b, 2)));
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(Math.floor(at / 1000 / 30)));
    const h = createHmac('sha1', key).update(counter).digest();
    const o = h[h.length - 1] & 0xf;
    const n =
        ((h[o] & 0x7f) << 24) | (h[o + 1] << 16) | (h[o + 2] << 8) | h[o + 3];

    return String(n % 1_000_000).padStart(6, '0');
}

const LAST_STEP = join(tmpdir(), 'rightally-live-last-totp-step');
const lastStep = (): number => {
    try {
        return Number(readFileSync(LAST_STEP, 'utf8')) || 0;
    } catch {
        return 0;
    }
};

export async function signIn(
    page: Page,
    who: keyof typeof PEOPLE,
): Promise<void> {
    expect(
        PASSWORD.length,
        'this run has a password (live-check.yml)',
    ).toBeGreaterThan(23);
    await page.goto(`${APP}/login`);
    await page.getByLabel('Email address').fill(PEOPLE[who]);
    await page.getByLabel('Password', { exact: true }).fill(PASSWORD);
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.waitForLoadState('networkidle');
    for (
        let attempt = 0;
        attempt < 5 && /two-factor-challenge/.test(page.url());
        attempt++
    ) {
        while (Date.now() % 30_000 > 25_000) await page.waitForTimeout(500);
        while (Math.floor(Date.now() / 30_000) <= lastStep())
            await page.waitForTimeout(1000);
        writeFileSync(LAST_STEP, String(Math.floor(Date.now() / 30_000)));
        await page.locator('input[name="code"]').fill(totp());
        await page.getByRole('button', { name: 'Continue' }).click();
        await page
            .waitForURL((u) => !/two-factor-challenge/.test(u.toString()), {
                timeout: 8_000,
            })
            .catch(() => undefined);
    }
    await expect(page).not.toHaveURL(/login|two-factor/);
}

/** What a tester must never see on a page: US-style dates and phones, no code words, no error page. */
export function problemsIn(text: string): string[] {
    const found: string[] = [];
    const iso = text.match(/(?<![\w/-])20\d\d-\d\d-\d\d(?![\w-])/);
    if (iso) found.push(`date shown as ${iso[0]}`);
    const word = text.match(
        /.{0,30}\b(null|undefined|NaN|\[object Object\])\b.{0,20}/,
    );
    if (word) found.push(`"${word[1]}" shown: …${word[0].trim()}…`);
    const phone = text.match(/\+1\d{10}\b/);
    if (phone) found.push(`phone shown as ${phone[0]}`);
    if (/Server Error|Something went wrong on our side|Whoops/i.test(text))
        found.push('an error page');

    return found;
}

export const shotName = (who: string, path: string): string =>
    `${who}-${
        path
            .replace(/^\//, '')
            .replace(/[^a-z0-9]+/gi, '-')
            .replace(/^-|-$/g, '') || 'home'
    }.png`;
