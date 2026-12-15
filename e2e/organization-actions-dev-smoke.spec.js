import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

test('dev Organization transaction form exposes localized actions', async ({ page }) => {
    await loginAs(page, 'user@example.test');
    await setLanguage(page, 'vi');
    expect((await page.goto('/organizations/default-organization/transactions')).status()).toBe(200);
    await page.getByTestId('organization-transaction-add').click();
    const form = page.getByTestId('organization-transaction-form');
    await expect(form.locator('#organization-transaction-type option[value="upcoming_expense"]')).toHaveText('Chi sắp tới');
    await form.locator('#organization-transaction-type').selectOption('upcoming_expense');
    await expect(form.locator('#organization-transaction-due')).toBeVisible();
    await page.getByTestId('modal-close').click();
    await page.getByTestId('dirty-leave').click();
    await setLanguage(page, 'en');
    await page.getByTestId('organization-transaction-add').click();
    await expect(form.locator('#organization-transaction-type option[value="upcoming_expense"]')).not.toHaveText('Chi sắp tới');
    await page.getByTestId('modal-close').click();
    await setLanguage(page, 'vi');
});
