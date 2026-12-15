import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test('organization roll-up requires the explicit permission in navigation and on the server', async ({ page }) => {
    await loginAs(page, 'rollup-old-rights-20261206@example.test');
    expect((await page.goto('/organizations/default-organization')).status()).toBe(200);
    await expect(page.getByTestId('app-shell')).toBeVisible();
    await expect(page.getByTestId('nav-link-organization-rollup-report')).toHaveCount(0);
    await expect(page.getByTestId('organization-rollup-link')).toHaveCount(0);
    expect((await page.goto('/organizations/default-organization/roll-up-report')).status()).toBe(403);

    await loginAs(page, 'rollup-only-20261206@example.test');
    expect((await page.goto('/organizations/default-organization/roll-up-report')).status()).toBe(200);
    await expect(page.getByTestId('app-shell')).toBeVisible();
    await expect(page.getByTestId('nav-link-organization-rollup-report')).toBeVisible();
    expect((await page.goto('/organizations/default-organization')).status()).toBe(403);
});
