import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

test('editing an amount preserves the projected budget date', async ({ page }) => {
    test.skip(!process.env.P02C_BUDGET_FIXTURE, 'Requires the explicitly provisioned projected budget fixture.');
    await loginAs(page, 'p02b-member@example.test');
    await setLanguage(page, 'vi');
    await page.goto('/personal/finance/budgets');
    const row = page.getByRole('row').filter({ hasText: process.env.P02C_BUDGET_FIXTURE });
    await expect(row).toContainText('2026-11-30');
    await row.locator('button').first().click();
    const modal = page.getByTestId('personal-budget-form-modal');
    await expect(modal.locator('#personal-budget-period')).toHaveValue('2026-11-30');
    await modal.locator('#personal-budget-amount').fill('600');
    const request = page.waitForRequest(req => req.method() === 'PUT' && /\/personal\/finance\/budgets\/\d+$/.test(new URL(req.url()).pathname));
    await modal.getByTestId('modal-primary-action').click();
    expect((await request).postDataJSON().period_start).toBe('2026-11-30');
    await expect(modal).toHaveCount(0);
    await expect(row).toContainText('2026-11-30');
    await expect(row).toContainText('600');

    await page.getByRole('button', { name: 'Thêm ngân sách' }).click();
    await modal.locator('#personal-budget-sub-category').click();
    await page.locator('.multiselect-dropdown:not(.is-hidden) .multiselect-option').filter({ hasText: process.env.P02C_BUDGET_FIXTURE }).click();
    await modal.locator('#personal-budget-period').fill('2026-11-01');
    await modal.locator('#personal-budget-amount').fill('700');
    await modal.getByTestId('modal-primary-action').click();
    await expect(modal).toHaveCount(0);
    await expect(row).toHaveCount(1);
    await expect(row).toContainText('2026-11-30');
    await expect(row).toContainText('700');
    if (process.env.P02C_SHOW_EDGE === '1') await page.waitForTimeout(10000);
});
