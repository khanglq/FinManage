import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test('organization owner can open the roll-up report on dev', async ({ page }) => {
    const failedAssets = [];
    page.on('response', (response) => {
        if (response.url().includes('/assets/') && response.status() >= 400) failedAssets.push(response.url());
    });
    await loginAs(page, 'user@example.test');
    expect((await page.goto('/organizations/default-organization')).status()).toBe(200);
    await expect(page.getByTestId('organization-rollup-link')).toBeVisible();
    await expect(page.getByTestId('nav-link-organization-rollup-report')).toBeVisible();
    expect((await page.goto('/organizations/default-organization/roll-up-report')).status()).toBe(200);
    await expect(page.getByTestId('app-shell')).toBeVisible();
    expect(failedAssets).toEqual([]);
});
