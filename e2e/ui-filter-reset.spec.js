import { expect, test } from '@playwright/test';
import { login, loginAs } from './support.js';

test.beforeEach(async ({ page }) => {
    await login(page);
});

test('account transaction history filter can be cleared back to the account page', async ({ page }) => {
    await loginAs(page, 'user@example.test');
    await page.goto('/organizations/default-organization/accounts');
    const accountPath = await page.locator('a[href^="/organizations/default-organization/accounts/"]').first().getAttribute('href');

    await page.goto(`${accountPath}?search=bonus&type=income&date_from=2026-01-01&date_to=2026-12-31`);
    const filterBar = page.locator('.filter-bar').first();

    await expect(filterBar).toBeVisible();
    await expect(filterBar.locator('.filter-actions .btn')).toHaveCount(2);
    const exportLink = page.getByTestId('account-history-export');
    await expect(exportLink).toHaveAttribute('href', /\/organizations\/default-organization\/transactions\/export\?/);
    const csv = await page.request.get(await exportLink.getAttribute('href'));
    expect(csv.status()).toBe(200);

    await filterBar.locator('.filter-actions .btn').nth(1).click();
    await expect(page).toHaveURL(new RegExp(`${escapeRegExp(accountPath)}$`));
});

test('monthly report filter can be cleared back to the default report', async ({ page }) => {
    await loginAs(page, 'user@example.test');
    await page.goto('/organizations/default-organization/reports/monthly?year=2025&type=income');
    const filterBar = page.locator('.filter-bar').first();

    await expect(filterBar).toBeVisible();
    await expect(filterBar.locator('.filter-actions .btn')).toHaveCount(2);

    await filterBar.locator('.filter-actions .btn').nth(1).click();
    await expect(page).toHaveURL(/\/reports\/monthly$/);
});

function escapeRegExp(value) {
    return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}
