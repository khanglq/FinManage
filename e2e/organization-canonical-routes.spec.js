import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test('Organization finance uses code-based pages and rejects old unscoped URLs', async ({ page }) => {
    await loginAs(page, 'user@example.test');
    for (const section of ['accounts', 'categories', 'transactions']) {
        expect((await page.goto(`/organization/${section}`)).status(), section).toBe(404);
        const response = await page.goto(`/organizations/default-organization/${section}`);
        expect(response.status(), section).toBe(200);
        await expect(page.getByTestId('app-shell')).toBeVisible();
    }
    expect((await page.goto('/organizations/default-organization/settings')).status()).toBe(200);
    await expect(page.getByTestId('app-shell')).toBeVisible();
    expect((await page.goto('/organizations/unknown-organization/settings')).status()).toBe(404);
});
