import { expect, test } from '@playwright/test';
import { loginAs, selectAppOption, setLanguage } from './support.js';

test('Organization category report preserves its scope for filters and CSV', async ({ page }) => {
    await loginAs(page, 'user@example.test');
    await setLanguage(page, 'vi');
    const base = '/organizations/default-organization/reports';
    for (const oldPath of ['/reports', '/reports/transactions', '/reports/export/monthly', '/reports/allreports']) {
        expect((await page.request.get(oldPath, { maxRedirects: 0 })).status()).toBe(404);
    }
    expect((await page.goto(base)).status()).toBe(200);
    const links = page.getByTestId('reports-hub').locator('a');
    await expect.poll(() => links.count()).toBeGreaterThan(0);
    for (const href of await links.evaluateAll(items => items.map(item => item.getAttribute('href')))) {
        expect(href).toMatch(/^\/organizations\/default-organization\//);
    }
    const tabs = page.locator('nav.report-tabs a');
    await expect.poll(() => tabs.count()).toBeGreaterThan(0);
    for (const href of await tabs.evaluateAll(items => items.map(item => item.getAttribute('href')))) {
        expect(href).toMatch(/^\/organizations\/default-organization\//);
    }
    await page.locator(`a[href="${base}/categories"]`).first().click();
    await expect(page).toHaveURL(`${base}/categories`);
    await expect(page.locator('main')).toContainText('Báo cáo Hạng mục chung');
    await selectAppOption(page, 'common-category-report-scope-select', 'Chỉ bản ghi dự án được phép');
    await expect(page).toHaveURL(new RegExp(`${base}/categories\\?scope=project_only`));
    const csv = page.getByTestId('export-csv');
    await expect(csv).toHaveAttribute('href', `${base}/export/categories?scope=project_only`);
    expect((await page.request.get(await csv.getAttribute('href'))).status()).toBe(200);
    await setLanguage(page, 'en');
    await expect(page.getByTestId('common-category-report-scope-select')).toBeVisible();
});
