import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test('USD personal budget and unlinked goal inherit scope currency', async ({ page }) => {
    const prefix = process.env.E2E_TEAM_CURRENCY_PREFIX;
    test.skip(!prefix || !/^http:\/\/127\.0\.0\.1:\d+$/.test(process.env.E2E_BASE_URL || ''), 'Requires isolated USD Personal fixture.');
    test.setTimeout(120000);
    await loginAs(page, prefix + '@example.test');
    await page.goto('/personal/finance/budgets?create=1');
    const budget = page.getByTestId('personal-budget-form-modal');
    await expect(budget).toBeVisible();
    await expect(budget).toContainText('USD');
    await expect(budget.locator('select[id*="currency"], input[id*="currency"]')).toHaveCount(0);
    await budget.locator('#personal-budget-sub-category').click();
    await page.locator('.multiselect-dropdown:not(.is-hidden) .multiselect-option').filter({ hasText: 'P04 supplies' }).click();
    await budget.locator('#personal-budget-period').fill('2049-08-01');
    await budget.locator('#personal-budget-amount').fill('17.25');
    await budget.getByTestId('modal-primary-action').click();
    await expect(budget).toHaveCount(0);
    await expect(page.locator('tbody tr').filter({ hasText: 'P04 supplies' })).toContainText('USD');

    await page.goto('/personal/finance/goals?create=1');
    const goal = page.getByTestId('personal-goal-form-modal');
    await expect(goal).toBeVisible();
    const name = 'USD independent ' + Date.now();
    await goal.locator('#personal-goal-name').fill(name);
    await goal.locator('#personal-goal-target').fill('99.25');
    await goal.getByTestId('modal-primary-action').click();
    await expect(goal).toHaveCount(0);
    await expect(page.locator('tbody tr').filter({ hasText: name })).toContainText('USD');
});
