import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

test.beforeEach(async ({ page }) => {
    await loginAs(page, 'user@example.test');
});

test('reports hub and report exports are available', async ({ page }) => {
    await page.goto('/organizations/default-organization/reports');
    await expect(page.getByTestId('reports-hub')).toBeVisible();
    await expect(page.getByTestId('reports-hub').locator('a[href="/organizations/default-organization/reports/accounts"]')).toBeVisible();

    await page.goto('/organizations/default-organization/reports/accounts');
    await expect(page.getByTestId('export-csv')).toBeVisible();
    await expect(page.getByTestId('export-copy')).toBeVisible();
    await expect(page.getByTestId('export-pdf')).toBeVisible();
    await expect(page.getByTestId('export-print')).toBeVisible();
});

test('report export actions follow selected language', async ({ page }) => {
    await page.goto('/organizations/default-organization/reports/accounts');
    await setLanguage(page, 'vi');
    await expect(page.getByTestId('export-copy')).toContainText('Sao chép');
    await expect(page.getByTestId('export-print')).toContainText('In');

    await setLanguage(page, 'en');
    await expect(page.getByTestId('export-copy')).toContainText('Copy');
    await expect(page.getByTestId('export-print')).toContainText('Print');
});
