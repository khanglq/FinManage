import { expect, test } from '@playwright/test';
import { csrfRequest, login, selectAppOption, setLanguage } from './support.js';

test('Organization budget uses its own category and becomes read-only when archived', async ({ page }) => {
    test.setTimeout(150000);
    const organization = '/organizations/E2E-LIFECYCLE-20261207';
    const budgets = `${organization}/budgets`;
    const categoryName = `Budget category ${Date.now()}`;
    const leafName = `Budget leaf ${Date.now()}`;
    let archived = false;
    await login(page);
    await setLanguage(page, 'vi');
    expect((await page.goto('/budgets')).status()).toBe(404);
    try {
        await page.goto(`${organization}/categories`);
        expect((await csrfRequest(page, 'POST', `${organization}/categories`, { form: { name: categoryName, type: 'expense', is_active: '1' } })).status()).toBe(302);
        await page.goto(`${organization}/categories`);
        const category = page.locator('.compact-list-item').filter({ hasText: categoryName });
        await category.getByTestId('category-sub-add-inline').click();
        const leafForm = page.getByTestId('sub-category-form-modal');
        await leafForm.locator('#sub-category-name').fill(leafName);
        const leafSaved = page.waitForResponse(r => r.url().endsWith('/sub-categories') && r.request().method() === 'POST');
        await leafForm.getByTestId('modal-primary-action').click();
        expect((await leafSaved).status()).toBeLessThan(400);
        await expect(leafForm).toHaveCount(0);
        expect((await page.goto(budgets)).status()).toBe(200);
        await page.getByTestId('budget-add-action').click();
        const form = page.getByTestId('budget-form-modal');
        await selectAppOption(page, 'budget-sub-category-select', leafName);
        await form.locator('#budget-amount').fill('5000');
        const saved = page.waitForResponse(r => r.url().endsWith(budgets) && r.request().method() === 'POST');
        await form.getByTestId('modal-primary-action').click();
        expect((await saved).status()).toBeLessThan(400);
        await expect(form).toHaveCount(0);
        await expect(page.getByText(leafName).first()).toBeVisible();
        await page.goto(`${organization}/settings`);
        await page.getByTestId('organization-settings-toggle').click();
        await page.getByTestId('confirm-dialog-confirm').click();
        await expect(page.getByTestId('organization-settings-toggle')).toContainText('Khôi phục');
        archived = true;
        expect((await page.goto(budgets)).status()).toBe(200);
        await expect(page.getByText(leafName).first()).toBeVisible();
        await expect(page.getByTestId('budget-add-action')).toHaveCount(0);
        expect((await csrfRequest(page, 'POST', budgets, { form: { sub_category_id: '1', period_start: '2026-12-01', amount: '100' } })).status()).toBe(404);
    } finally {
        if (archived) {
            await page.goto(`${organization}/settings`);
            await page.getByTestId('organization-settings-toggle').click();
            await page.getByTestId('confirm-dialog-confirm').click();
            await expect(page.getByTestId('organization-settings-toggle')).toContainText('Lưu trữ');
        }
    }
});
