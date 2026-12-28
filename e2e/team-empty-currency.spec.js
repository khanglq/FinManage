import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test('Team empty totals respect currency, history and balance permissions', async ({ page }) => {
    const code = process.env.E2E_TEAM_CURRENCY_PREFIX;
    test.skip(!code, 'Requires the isolated E2E_TEAM_CURRENCY_PREFIX fixture.');
    await loginAs(page, code + '@example.test');
    const visit = async (suffix, reports = false) => {
        const response = await page.goto('/teams/' + code + '-' + suffix + (reports ? '/reports' : ''));
        expect(response.status()).toBe(200);
    };
    await visit('usd');
    await expect(page.getByTestId('team-overview-balance-USD')).toContainText(/0[,.]00 USD/);
    await visit('usd', true);
    await expect(page.getByTestId('team-report-summary-USD')).toContainText(/0[,.]00 USD/);
    await expect(page.getByTestId('team-report-contributions-USD')).toContainText(/0[,.]00 USD/);
    await expect(page.getByTestId('team-report-summary-VND')).toHaveCount(0);
    for (const reports of [false, true]) {
        await visit('unset', reports);
        await expect(page.getByTestId('team-currency-status')).toContainText(/Chưa xác lập tiền tệ|Currency not set/);
    }
    await visit('conflict', true);
    await expect(page.getByTestId('team-currency-status')).toContainText(/Tiền tệ chưa xác định|Unknown currency/);
    await expect(page.locator('[data-testid^="team-report-summary-"]')).toHaveCount(0);
    await visit('restricted');
    await expect(page.getByTestId('team-workspace')).toBeVisible();
    await expect(page.locator('[data-testid^="team-overview-balance-"]')).toHaveCount(0);
    await expect(page.getByTestId('team-currency-status')).toHaveCount(0);
});
