import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test('organization workspace requires active membership even for system administrators', async ({ page }) => {
    const forbidden = process.env.E2E_ADMIN_FORBIDDEN_ORG || 'default-organization';
    await loginAs(page, 'admin@example.test');
    expect((await page.goto(`/organizations/${encodeURIComponent(forbidden)}`)).status()).toBe(404);
    expect((await page.goto(`/organizations/${encodeURIComponent(forbidden)}/projects`)).status()).toBe(404);
    await loginAs(page, 'user@example.test');
    expect((await page.goto('/organizations/default-organization/projects')).status()).toBe(200);
    await expect(page.getByTestId('portfolio-table')).toBeVisible();
});
