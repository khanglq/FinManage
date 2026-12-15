import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

test('Organization transaction filters narrow results and reset', async ({ page }) => {
    const base = '/organizations/default-organization/transactions';
    await loginAs(page, 'user@example.test');
    await setLanguage(page, 'vi');
    expect((await page.request.get('/transactions')).status()).toBe(404);
    expect((await page.request.get('/transactions/export')).status()).toBe(404);
    expect((await page.goto(base)).status()).toBe(200);
    const filters = page.getByTestId('organization-transaction-filters');
    await expect(page.getByTestId('organization-transaction-summary').first()).toBeVisible();
    await expect(page.getByTestId('export-copy')).toBeVisible();
    await expect(page.getByTestId('export-pdf')).toBeVisible();
    await expect(page.getByTestId('export-print')).toBeVisible();
    await expect(filters.getByTestId('organization-filter-account-select')).toBeVisible();
    await filters.locator('#organization-filter-search').fill('unlikely-e2e-filter-4a918d');
    await filters.getByRole('button', { name: 'Lọc', exact: true }).click();
    await expect(page).toHaveURL(/search=unlikely-e2e-filter-4a918d/);
    await expect(page.locator('tbody tr')).toHaveCount(0);
    const exportLink = page.getByTestId('organization-transaction-export');
    await expect(exportLink).toHaveAttribute('href', /search=unlikely-e2e-filter-4a918d/);
    const csv = await page.request.get(await exportLink.getAttribute('href'));
    expect(csv.status()).toBe(200);
    expect((await csv.text()).trim().split(/\r?\n/)).toHaveLength(1);
    await filters.getByRole('button', { name: 'Xóa lọc' }).click();
    await expect(page).toHaveURL(new RegExp(`${base}$`));
    await expect(filters.locator('#organization-filter-search')).toHaveValue('');
    await setLanguage(page, 'en');
    await expect(filters.getByRole('button', { name: 'Clear filters' })).toBeVisible();
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(filters.getByTestId('organization-filter-account-select')).toBeVisible();
    await expect(filters.getByRole('button', { name: 'Clear filters' })).toBeVisible();
    const filterLayout = await filters.evaluate((element) => {
        const bounds = element.getBoundingClientRect();
        return {
            viewportWidth: document.documentElement.clientWidth,
            left: bounds.left,
            right: bounds.right,
            scrollWidth: element.scrollWidth,
            clientWidth: element.clientWidth,
        };
    });
    expect(filterLayout.left).toBeGreaterThanOrEqual(0);
    expect(filterLayout.right).toBeLessThanOrEqual(filterLayout.viewportWidth);
    expect(filterLayout.scrollWidth).toBeLessThanOrEqual(filterLayout.clientWidth);
});
