import {defineConfig} from '@playwright/test';

export default defineConfig({
    testDir: '.',
    testMatch: ['budget-history.spec.js', 'k02-accounts.spec.js'],
    timeout: 60000,
    retries: 0,
    workers: 1,
    use: {baseURL: process.env.E2E_BASE_URL, channel: 'msedge', headless: false},
});
