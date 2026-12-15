import { expect, test } from '@playwright/test';
import { csrfRequest, loginAs, selectAppOption, setLanguage } from './support.js';

test('personal quick actions open the requested form and clear the URL intent', async ({ page }) => {
    await loginAs(page, 'admin@example.test');
    for (const [action, modal] of [
        ['personal-income', 'personal-transaction-form-modal'],
        ['personal-expense', 'personal-transaction-form-modal'],
        ['personal-account', 'personal-account-form-modal'],
        ['personal-category', 'personal-category-form-modal'],
        ['personal-budget', 'personal-budget-form-modal'],
        ['personal-goal', 'personal-goal-form-modal'],
    ]) {
        await page.getByTestId('quick-create-menu').click();
        await page.getByTestId(`quick-create-${action}`).click();
        const form = page.getByTestId(modal);
        await expect(form).toBeVisible();
        await expect.poll(() => new URL(page.url()).searchParams.has('create')).toBe(false);
        await form.getByTestId('modal-close').click();
        await expect(form).toBeHidden();
    }
});

test('missing page retains session, language, and a usable home action', async ({ page }) => {
    await loginAs(page, 'admin@example.test');
    await setLanguage(page, 'vi');
    const response = await page.goto('/w03-page-that-does-not-exist');
    expect(response.status()).toBe(404);
    await expect(page.getByTestId('http-error-page')).toContainText('Không tìm thấy trang');
    await expect(page.getByTestId('http-error-action')).toHaveAttribute('href', '/personal/finance');
    await page.getByTestId('http-error-action').click();
    await expect(page.getByTestId('app-shell')).toBeVisible();
});

test('account type is selectable and follows the chosen interface language', async ({ page }) => {
    await loginAs(page, 'admin@example.test');
    await setLanguage(page, 'vi');
    await page.goto('/personal/finance/accounts');
    await page.getByTestId('personal-account-add').click();
    const form = page.getByTestId('personal-account-form-modal');
    const name = `W03 Account ${Date.now()}`;
    await form.getByTestId('personal-account-name').fill(name);
    await selectAppOption(page, 'personal-account-type-select', 'Ngân hàng');
    await form.getByTestId('modal-primary-action').click();
    await expect(form).toBeHidden();
    const row = page.getByRole('row').filter({ hasText: name });
    await expect(row).toContainText('Ngân hàng');
    await setLanguage(page, 'en');
    await expect(row).toContainText('Bank');
    await setLanguage(page, 'vi');
    await expect(row).toContainText('Ngân hàng');
});

test('personal account balances show the account currency', async ({ page }) => {
    await loginAs(page, 'admin@example.test');
    const name = `W03 USD ${Date.now()}`;
    const response = await csrfRequest(page, 'POST', '/personal/finance/accounts', {
        form: { name, opening_balance: '25.00', type: 'bank', currency: 'USD' },
    });
    expect(response.status()).toBe(302);
    await page.goto('/personal/finance/accounts');
    const row = page.getByRole('row').filter({ hasText: name });
    await expect(row).toBeVisible();
    await expect(row.locator('td').nth(2)).toContainText('USD');
    await expect(row.locator('td').nth(3)).toContainText('USD');
});
