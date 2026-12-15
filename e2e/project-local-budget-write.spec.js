import { expect, test } from '@playwright/test';
import { loginAs, selectAppOption } from './support.js';

test('project budget saves a single local category', async ({ page }) => {
    const period = `${2200 + (Date.now() % 2000)}-${String(1 + (Date.now() % 12)).padStart(2, '0')}-01`;
    await loginAs(page, 'project.manager@example.test');
    await page.goto('/projects/FACTORY-A/budgets');
    await page.getByTestId('project-budget-add-action').click();
    const form = page.getByTestId('project-budget-form-modal');
    await selectAppOption(page, 'project-budget-project-category-select', 'Construction / Labor');
    await form.locator('#project-budget-period').fill(period);
    await form.locator('#project-budget-amount').fill('7500');
    const response = page.waitForResponse(r => r.url().endsWith('/projects/FACTORY-A/budgets') && r.request().method() === 'POST');
    await form.getByTestId('modal-primary-action').click();
    expect((await response).status()).toBeLessThan(400);
    await expect(form).toHaveCount(0);
    await expect(page.locator('[data-testid^="project-budget-row-"]').filter({ hasText: period })).toContainText('Construction / Labor');
});
