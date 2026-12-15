import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test('project budget and dashboard use local category on the prepared fixture', async ({ page }) => {
    await loginAs(page, 'project.manager@example.test');
    const dashboard = await page.goto('/projects/FACTORY-A');
    expect(dashboard.status()).toBe(200);
    await expect(page.getByTestId('project-dashboard-project-category-breakdown')).toContainText('Labor');
    const budgets = await page.goto('/projects/FACTORY-A/budgets');
    expect(budgets.status()).toBe(200);
    await expect(page.locator('[data-testid^="project-budget-row-"]').filter({ hasText: 'Construction / Labor' }).first()).toBeVisible();
});
