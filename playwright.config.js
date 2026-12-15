import { defineConfig, devices } from '@playwright/test';

export default defineConfig({
    testDir: './e2e',
    timeout: 60000,
    workers: 1,
    expect: {
        timeout: 15000,
    },
    fullyParallel: false,
    retries: 0,
    reporter: [['list'], ['html', { open: 'never' }]],
    use: {
        baseURL: process.env.E2E_BASE_URL || 'https://finmanage.dev',
        ignoreHTTPSErrors: true,
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    projects: [
        {
            name: 'edge',
            use: {
                ...devices['Desktop Chrome'],
                browserName: 'chromium',
                channel: process.env.PLAYWRIGHT_CHANNEL || 'msedge',
            },
        },
    ],
});
