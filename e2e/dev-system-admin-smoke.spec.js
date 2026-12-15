import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test('system administrator opens the real administration pages and an active Project', async ({ page }) => {
    const assetErrors = [];
    page.on('response', response => {
        if (response.url().includes('/assets/') && response.status() >= 400) assetErrors.push(response.url());
    });
    await loginAs(page, 'admin@example.test');
    for (const path of ['/admin', '/admin/users', '/settings/roles']) {
        const response = await page.goto(path);
        expect(response.status(), path).toBe(200);
        await expect(page).toHaveURL(new RegExp(`${path.replaceAll('/', '\\/')}$`));
        await expect(page.getByTestId('app-shell'), path).toBeVisible();
    }
    await expect(page.getByTestId('nav-link-admin-overview')).toBeVisible();
    await expect(page.getByTestId('nav-link-admin-users')).toBeVisible();
    const response = await page.goto('/projects/E2E-1783140672162/transactions');
    expect(response.status()).toBe(200);
    await expect(page.getByTestId('project-transaction-add-action')).toBeVisible();
    expect(assetErrors).toEqual([]);
});
