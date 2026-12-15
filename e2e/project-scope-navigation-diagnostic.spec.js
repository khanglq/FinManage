import { expect, test } from '@playwright/test';
import { login } from './support.js';

test('created project can be opened from its list', async ({ page }) => {
    await login(page);
    await page.goto('/projects');
    const link = page.getByRole('link', { name: 'E2E Project 1796476894115', exact: true });
    await expect(link).toBeVisible();
    await link.click();
    await expect(page).toHaveURL(/\/projects\/E2E-1796476894115/);
    await expect(page.getByTestId('project-dashboard-kpis')).toBeVisible();
});
