import { defineConfig, devices } from '@playwright/test';

/*
 * Live checks (30 Dec 2026): the same kind of browser journeys as e2e/, but against the real test site rightally.app,
 * signed in to the test brokerage QA Realty with a password and two-step key made for this run only
 * (.github/workflows/live-check.yml). No traces are kept: they would hold the run's password. Screenshots of every
 * page checked are kept for the retest and story PDFs.
 */
export default defineConfig({
    testDir: './e2e-live',
    outputDir: './test-results/live',
    fullyParallel: false,
    workers: 1, // one owner sign-in at a time (two-step codes are single use)
    retries: 1,
    timeout: 15 * 60_000, // a whole menu sweep is one test
    reporter: [
        ['line'],
        ['html', { open: 'never', outputFolder: 'playwright-report-live' }],
    ],
    use: {
        trace: 'off',
        screenshot: 'only-on-failure',
        timezoneId: 'Asia/Kolkata', // the testers' own settings: dates must still read the US way
        locale: 'en-IN',
    },
    projects: [
        {
            name: 'desktop',
            use: {
                ...devices['Desktop Chrome'],
                viewport: { width: 1280, height: 900 },
            },
        },
        { name: 'phone', use: { ...devices['Pixel 7'] }, grep: /@phone/ },
    ],
});
