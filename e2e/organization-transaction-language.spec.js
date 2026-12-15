import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

test('organization upcoming income title follows selected language', async ({ page }) => {
    await loginAs(page, 'user@example.test');
    await setLanguage(page, 'en');
    for (const path of ['/income', '/expense', '/upcoming-income', '/upcoming-expense']) {
        expect((await page.request.get(path, { maxRedirects: 0 })).status()).toBe(404);
    }
    expect((await page.goto('/organizations/default-organization/transactions?type=upcoming_income')).status()).toBe(200);
    await expect(page.getByRole('heading', { name: 'Upcoming income', exact: true }).first()).toBeVisible();
    await setLanguage(page, 'vi');
    await expect(page.getByRole('heading', { name: 'Thu sắp tới', exact: true }).first()).toBeVisible();
    await page.getByTestId('organization-transaction-add').click();
    await expect(page.locator('#organization-transaction-type')).toHaveValue('upcoming_income');
    const accountOptions = page.locator('#organization-transaction-account option');
    const accountName = (await accountOptions.nth(1).innerText()).trim();
    await page.getByTestId('organization-transaction-account-search').fill(accountName);
    await expect(accountOptions).toHaveCount(2);
    await expect(accountOptions.nth(1)).toContainText(accountName);
    await page.getByTestId('organization-transaction-account-search').fill('no-account-4a918d');
    await expect(accountOptions).toHaveCount(1);
    await page.getByTestId('organization-transaction-category-search').fill('no-category-4a918d');
    await expect(page.locator('#organization-transaction-category option')).toHaveCount(1);
    await page.getByTestId('modal-cancel-action').click();
});
