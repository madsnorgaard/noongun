import { defineConfig } from '@playwright/test';

const baseURL = process.env.SMOKE_BASE_URL ?? 'http://127.0.0.1:8090';

export default defineConfig({
    testDir: 'tests/Browser',
    outputDir: 'tests/Browser/results',
    fullyParallel: false,
    workers: 1,
    retries: 0,
    forbidOnly: Boolean(process.env.CI),
    timeout: 60_000,
    reporter: [
        ['list'],
        ['html', { outputFolder: 'tests/Browser/report', open: 'never' }],
    ],
    use: {
        baseURL,
        browserName: 'chromium',
        viewport: { width: 1440, height: 900 },
        locale: 'en-GB',
        timezoneId: 'Africa/Johannesburg',
        trace: 'retain-on-failure',
    },
    projects: [
        { name: 'light', use: { colorScheme: 'light' } },
        { name: 'dark', use: { colorScheme: 'dark' } },
    ],
});
