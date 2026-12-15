import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

test('project manager can inspect settings and viewer is denied', async ({ page }) => {
    await loginAs(page, 'project.manager@example.test');
    await setLanguage(page, 'vi');
    expect((await page.goto('/projects/FACTORY-A/settings')).status()).toBe(200);
    await expect(page.getByTestId('project-settings-form')).toBeVisible();
    await expect(page.getByTestId('project-settings-save')).toBeDisabled();
    await expect(page.locator('#project-settings-status')).toHaveValue('paused');
    await expect(page.getByTestId('nav-link-project-settings')).toBeVisible();
    await page.goto('/projects/FACTORY-A/transactions');
    await expect(page.getByTestId('project-transactions-read-only')).toBeVisible();
    await expect(page.getByTestId('project-transaction-add-action')).toHaveCount(0);
    await page.goto('/projects/FACTORY-A/settings');
    await setLanguage(page, 'en');
    await expect(page.getByTestId('page-header')).toContainText('Project settings');
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(2);
    await loginAs(page, 'project.viewer@example.test');
    const response = await page.goto('/projects/FACTORY-A/settings');
    expect([403, 404]).toContain(response.status());
});
