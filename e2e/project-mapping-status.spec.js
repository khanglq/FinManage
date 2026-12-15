import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

test('project mapping status is scoped, readable and localized', async ({ page }) => {
    await loginAs(page, 'project.manager@example.test');
    await setLanguage(page, 'vi');
    expect((await page.goto('/projects/FACTORY-A/mapping-status')).status()).toBe(200);
    await expect(page.getByTestId('nav-link-project-mapping-status')).toBeVisible();
    await expect(page.getByTestId('page-header')).toContainText('Trạng thái ánh xạ');
    await expect(page.getByTestId('project-mapping-table').or(page.getByTestId('project-mapping-empty'))).toBeVisible();
    await expect(page.getByRole('main')).toContainText('ánh xạ mặc định');
    await expect(page.getByRole('main')).not.toContainText('Private target');
    await setLanguage(page, 'en');
    await expect(page.getByTestId('page-header')).toContainText('Mapping status');
    await expect(page.getByRole('main')).toContainText('default mapping');
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(2);
    await loginAs(page, 'outsider@example.test');
    const denied = await page.goto('/projects/FACTORY-A/mapping-status');
    expect([403, 404]).toContain(denied.status());
});
