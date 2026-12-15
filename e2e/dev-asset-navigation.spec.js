import { expect, test } from '@playwright/test';
import { login } from './support.js';

test('dev Project navigation loads its dynamic assets from the configured build', async ({ page }) => {
    const assetErrors = [];
    page.on('response', (response) => {
        if (response.url().includes('/assets/') && response.status() >= 400) assetErrors.push(response.url());
    });
    await login(page);
    await page.goto('/projects');
    await page.getByRole('link', { name: 'Factory A', exact: true }).click();
    await expect(page).toHaveURL(/\/projects\/FACTORY-A/);
    await expect(page.getByTestId('project-dashboard-kpis')).toBeVisible();
    expect(assetErrors).toEqual([]);
});
