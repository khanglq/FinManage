import { expect, test } from '@playwright/test';
import { login } from './support.js';

test.beforeEach(async ({ page }) => {
    await login(page);
});

test('accounts budgets goals categories and users use modal-first create flow', async ({ page }) => {
    const pages = [
        ['/organizations/default-organization/accounts', 'account-add-action', 'account-form-modal'],
        ['/organizations/default-organization/budgets', 'budget-add-action', 'budget-form-modal'],
        ['/organizations/default-organization/goals', 'goal-add-action', 'goal-form-modal'],
        ['/organizations/default-organization/categories', 'category-add-action', 'category-form-modal'],
        ['/settings/users', 'user-add-action', 'user-form-modal'],
    ];

    for (const [path, actionTestId, modalTestId] of pages) {
        await page.goto(path);
        await expect(page.getByTestId('app-shell')).toBeVisible();
        await expect(page.getByTestId(actionTestId)).toBeVisible();
        await expect(page.getByTestId(modalTestId)).toHaveCount(0);

        await page.getByTestId(actionTestId).click();
        await expect(page.getByTestId(modalTestId)).toBeVisible();
        await page.getByTestId('modal-close').click();
        await expect(page.getByTestId(modalTestId)).toHaveCount(0);
    }
});

test('master page hide actions use the themed confirmation modal', async ({ page }) => {
    for (const path of ['/organizations/default-organization/accounts', '/organizations/default-organization/budgets', '/organizations/default-organization/goals', '/organizations/default-organization/categories', '/settings/users']) {
        await page.goto(path);

        const hideButton = page.locator('button.btn-outline-danger').first();
        await expect(hideButton).toBeVisible();
        await hideButton.click();

        const dialog = page.getByTestId('confirm-dialog');
        await expect(dialog).toBeVisible();
        await expect(dialog.getByTestId('modal-close')).toBeVisible();
        await expect(dialog.getByTestId('confirm-dialog-cancel')).toBeVisible();
        await expect(dialog.getByTestId('confirm-dialog-confirm')).toBeVisible();

        await dialog.getByTestId('confirm-dialog-cancel').click();
        await expect(dialog).toHaveCount(0);
    }
});

test('master page primary actions and category inline actions use icon buttons', async ({ page }) => {
    for (const [path, actionTestId] of [
        ['/organizations/default-organization/categories', 'category-add-action'],
        ['/organizations/default-organization/categories', 'sub-category-add-action'],
        ['/organizations/default-organization/budgets', 'budget-add-action'],
        ['/organizations/default-organization/goals', 'goal-add-action'],
    ]) {
        await page.goto(path);
        await expect(page.getByTestId(actionTestId).locator('svg')).toBeVisible();
    }

    await page.goto('/organizations/default-organization/categories');
    await expect(page.getByRole('button', { name: '+' })).toHaveCount(0);
    await expect(page.getByTestId('category-sub-add-inline').first().locator('svg')).toBeVisible();
});

test('forms use themed app selects instead of native browser select popups', async ({ page }) => {
    for (const [path, actionTestId, modalTestId, selectTestId] of [
        ['/settings/users', 'user-add-action', 'user-form-modal', 'user-status-select'],
        ['/organizations/default-organization/categories', 'category-add-action', 'category-form-modal', 'category-type-select'],
        ['/organizations/default-organization/budgets', 'budget-add-action', 'budget-form-modal', 'budget-sub-category-select'],
        ['/organizations/default-organization/goals', 'goal-add-action', 'goal-form-modal', 'goal-status-select'],
    ]) {
        await page.goto(path);
        await page.getByTestId(actionTestId).click();

        const modal = page.getByTestId(modalTestId);
        await expect(modal).toBeVisible();
        await expect(modal.locator('select.form-select:not([data-testid="modal-scope-switcher"])')).toHaveCount(0);
        if (path === '/organizations/default-organization/budgets') {
            const currency = modal.getByTestId('budget-currency-select');
            await currency.click();
            await page.locator('.multiselect-dropdown:not(.is-hidden) .multiselect-option').getByText('USD', { exact: true }).click();
            await expect(currency).toContainText('USD');
            await currency.click();
            await page.locator('.multiselect-dropdown:not(.is-hidden) .multiselect-option').getByText('VND', { exact: true }).click();
        }

        const appSelect = modal.getByTestId(selectTestId);
        await expect(appSelect).toBeVisible();
        await appSelect.click();
        await expect(page.locator('.multiselect-dropdown:not(.is-hidden)').first()).toBeVisible();
        await page.keyboard.press('Escape');
        await page.getByTestId('modal-close').click();
    }
});

test('edit forms preload current app select option values', async ({ page }) => {
    await page.goto('/organizations/default-organization/budgets');
    const budgetItem = page.locator('.compact-list-item').filter({ hasText: 'Food / Lunch' }).first();
    await expect(budgetItem).toBeVisible();
    await budgetItem.locator('button.btn-outline-primary').first().click();

    const budgetSelect = page.getByTestId('budget-sub-category-select');
    await expect(budgetSelect).toBeVisible();
    await expect(page.getByTestId('budget-currency-select').locator('.multiselect.is-disabled')).toBeVisible();
    await expect(budgetSelect.locator('.multiselect-single-label')).toContainText('Food / Lunch');

    await budgetSelect.click();
    await expect(page.locator('.multiselect-dropdown:not(.is-hidden) .multiselect-option[data-selected]').filter({ hasText: 'Food / Lunch' })).toBeVisible();
    await page.keyboard.press('Escape');
    await page.getByTestId('modal-close').click();

    await page.goto('/organizations/default-organization/goals');
    const goalItem = page.locator('.compact-list-item').filter({ hasText: 'Emergency Fund' }).first();
    await expect(goalItem).toBeVisible();
    await goalItem.locator('button.btn-outline-primary').first().click();

    await expect(page.getByTestId('goal-account-select').locator('.multiselect-single-label')).toContainText('Bank Account');
});
