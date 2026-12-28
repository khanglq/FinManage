import { expect, test as base } from '@playwright/test';
import { readFile } from 'node:fs/promises';

const test = process.env.FINMANAGE_E2E_CDP_URL ? base.extend({
    browser: async ({ playwright }, use) => {
        const browser = await playwright.chromium.connectOverCDP(process.env.FINMANAGE_E2E_CDP_URL);
        try { await use(browser); } finally { await browser.close(); }
    },
    context: async ({ browser }, use) => {
        const context = browser.contexts()[0];
        if (!context) throw new Error('A visible browser context is required.');
        await use(context);
    },
    page: async ({ context }, use) => {
        const page = context.pages().find(item => item.url().startsWith(process.env.E2E_BASE_URL))
            || context.pages().find(item => item.url() === 'about:blank') || await context.newPage();
        await use(page);
    },
}) : base;
if (process.env.FINMANAGE_E2E_CDP_URL) test.use({ trace: 'off', screenshot: 'off', actionTimeout: 15000, navigationTimeout: 30000 });

test('owner sees blockers, archives a ready team, reads history and restores it', async ({ page }) => {
    test.setTimeout(90000);
    const baseUrl = process.env.E2E_BASE_URL;
    const fixtureFile = process.env.FINMANAGE_LIFECYCLE_FIXTURE_FILE;
    const cookieFile = process.env.FINMANAGE_REVIEW_COOKIE_FILE;
    if (!baseUrl || !fixtureFile || !cookieFile) throw new Error('Lifecycle E2E fixture configuration is required.');
    const fixture = JSON.parse(await readFile(fixtureFile, 'utf8'));
    const cookie = JSON.parse(await readFile(cookieFile, 'utf8'));
    await page.context().addCookies([{ ...cookie, url: baseUrl }]);
    const goto = path => page.goto(new URL(path, baseUrl).href);

    await goto(`/teams/${fixture.blocked}/settings`);
    const blockers = page.getByTestId('team-lifecycle-blockers');
    await expect(blockers).toBeVisible();
    await expect(blockers.locator('li')).toHaveCount(2);
    await expect(page.getByTestId('team-lifecycle-toggle')).toBeDisabled();

    await goto(`/teams/${fixture.ready}/settings`);
    const toggle = page.getByTestId('team-lifecycle-toggle');
    await expect(toggle).toBeEnabled();
    const initialLabel = await toggle.innerText();
    await toggle.click();
    await expect(page.getByTestId('confirm-dialog')).toBeVisible();
    await page.getByTestId('confirm-dialog-cancel').click();
    await expect(toggle).toHaveText(initialLabel);
    await toggle.click();
    await page.getByTestId('confirm-dialog-confirm').click();
    await expect(toggle).not.toHaveText(initialLabel);
    await goto(`/teams/${fixture.ready}/accounts`);
    await expect(page.getByTestId('team-account-table')).toContainText('Lifecycle history account');
    await expect(page.getByTestId('team-account-add')).toHaveCount(0);
    await expect(page.getByTestId('team-account-table').getByRole('button')).toHaveCount(0);
    await goto(`/teams/${fixture.ready}/settings`);
    await page.getByTestId('team-lifecycle-toggle').click();
    await page.getByTestId('confirm-dialog-confirm').click();
    await expect(page.getByTestId('team-lifecycle-toggle')).toHaveText(initialLabel);
    await goto(`/teams/${fixture.ready}/accounts`);
    await expect(page.getByTestId('team-account-table')).toContainText('Lifecycle history account');
    await expect(page.getByTestId('team-account-add')).toBeVisible();
});
