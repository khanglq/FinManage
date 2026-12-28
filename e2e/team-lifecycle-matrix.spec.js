import { expect, test as base } from '@playwright/test';
import { readFile } from 'node:fs/promises';
import { csrfRequest, setLanguage } from './support.js';

const test = process.env.FINMANAGE_E2E_CDP_URL ? base.extend({
    browser: async ({ playwright }, use) => {
        const browser = await playwright.chromium.connectOverCDP(process.env.FINMANAGE_E2E_CDP_URL);
        try { await use(browser); } finally { await browser.close(); }
    },
    context: async ({ browser }, use) => {
        const context = browser.contexts()[0];
        if (!context) throw new Error('Visible Edge context required.');
        await use(context);
    },
    page: async ({ context }, use) => {
        const page = context.pages().find(item => item.url().startsWith(process.env.E2E_BASE_URL))
            || context.pages().find(item => item.url() === 'about:blank') || await context.newPage();
        await use(page);
    },
}) : base;
if (process.env.FINMANAGE_E2E_CDP_URL) test.use({ trace: 'off', screenshot: 'off', actionTimeout: 15000, navigationTimeout: 30000 });

async function session(page, file) {
    const cookie = JSON.parse(await readFile(file, 'utf8'));
    await page.context().addCookies([{ ...cookie, url: process.env.E2E_BASE_URL }]);
}

test('owner sees the specific reason for each unfinished Team obligation', async ({ page }) => {
    test.setTimeout(120000);
    const fixtures = JSON.parse(await readFile(process.env.FINMANAGE_LIFECYCLE_MATRIX, 'utf8'));
    await session(page, process.env.FINMANAGE_REVIEW_COOKIE_FILE);
    const reasons = {
        split: /khoản chia|split/i,
        draft: /quyết toán|settlement/i,
        debt: /công nợ|debt/i,
        payment: /thanh toán|payment/i,
        contribution: /đóng quỹ|contribution/i,
    };
    await page.goto(new URL(`/teams/${fixtures.ready}/settings`, process.env.E2E_BASE_URL).href);
    await setLanguage(page, 'vi');
    for (const [kind, reason] of Object.entries(reasons)) {
        const response = await page.goto(new URL(`/teams/${fixtures[kind]}/settings`, process.env.E2E_BASE_URL).href);
        expect(response.status()).toBe(200);
        await expect(page.getByTestId('team-lifecycle-blockers')).toContainText(reason);
        await expect(page.getByTestId('team-lifecycle-toggle')).toBeDisabled();
    }
    await setLanguage(page, 'en');
    const english = { split: 'A split or settlement period is not finalized.', draft: 'A split or settlement period is not finalized.',
        debt: 'There is outstanding or unreconciled debt.', payment: 'A payment is awaiting confirmation.',
        contribution: 'A contribution is awaiting confirmation.' };
    for (const [kind, reason] of Object.entries(english)) {
        await page.goto(new URL(`/teams/${fixtures[kind]}/settings`, process.env.E2E_BASE_URL).href);
        await expect(page.getByTestId('team-lifecycle-blockers')).toContainText(reason);
        await expect(page.getByTestId('team-lifecycle-toggle')).toBeDisabled();
    }
});

test('a Team admin cannot archive or see the owner-only lifecycle action', async ({ page }) => {
    const fixtures = JSON.parse(await readFile(process.env.FINMANAGE_LIFECYCLE_MATRIX, 'utf8'));
    await session(page, process.env.FINMANAGE_OTHER_COOKIE_FILE);
    const baseUrl = process.env.E2E_BASE_URL;
    const response = await page.goto(new URL(`/teams/${fixtures.ready}/settings`, baseUrl).href);
    expect(response.status()).toBe(200);
    await expect(page.getByTestId('team-lifecycle-toggle')).toHaveCount(0);
    const result = await csrfRequest(page, 'PATCH', new URL(`/teams/${fixtures.ready}/lifecycle`, baseUrl).href, {
        data: { status: 'archived', version: '0'.repeat(64) },
    });
    expect(result.status()).toBe(403);
});

test('a stale owner tab reports the conflict and cannot apply the old state', async ({ page, context }) => {
    test.setTimeout(90000);
    const fixtures = JSON.parse(await readFile(process.env.FINMANAGE_LIFECYCLE_MATRIX, 'utf8'));
    await session(page, process.env.FINMANAGE_REVIEW_COOKIE_FILE);
    const url = new URL(`/teams/${fixtures.ready}/settings`, process.env.E2E_BASE_URL).href;
    await page.goto(url);
    const stale = await context.newPage();
    try {
        await stale.goto(url);
        await page.getByTestId('team-lifecycle-toggle').click();
        await page.getByTestId('confirm-dialog-confirm').click();
        await expect(page.getByTestId('team-lifecycle-toggle')).toContainText(/khôi phục|restore/i);
        await stale.getByTestId('team-lifecycle-toggle').click();
        await stale.getByTestId('confirm-dialog-confirm').click();
        await expect(stale.getByRole('alert')).toContainText(/thay đổi|changed|reload/i);
        await page.getByTestId('team-lifecycle-toggle').click();
        await page.getByTestId('confirm-dialog-confirm').click();
        await expect(page.getByTestId('team-lifecycle-toggle')).toContainText(/lưu trữ|archive/i);
    } finally {
        await stale.close();
    }
});
