import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

test('Organization account report uses scoped filters and export', async ({ page }) => {
    test.setTimeout(120000);
    const base = '/organizations/default-organization';
    await loginAs(page, 'user@example.test');
    await setLanguage(page, 'vi');
    expect((await page.goto('/accounts')).status()).toBe(404);
    expect((await page.goto(`${base}/accounts`)).status()).toBe(200);
    await page.getByTestId('page-header').getByRole('link', { name: 'Báo cáo tài khoản', exact: true }).click();
    await expect(page).toHaveURL(`${base}/reports/accounts`);
    await expect(page.getByRole('heading', { name: 'Báo cáo tài khoản' })).toBeVisible();
    await page.locator('#account-from').fill('2026-01-01');
    await page.locator('#account-to').fill('2026-12-31');
    await page.getByRole('button', { name: 'Áp dụng bộ lọc' }).click();
    await expect(page).toHaveURL(new RegExp(`${base}/reports/accounts\\?`));
    await expect(page.locator('#account-from')).toHaveValue('2026-01-01');
    const csv = await page.request.get(`${base}/reports/export/accounts?date_from=2026-01-01&date_to=2026-12-31`);
    expect(csv.status()).toBe(200);
    expect(await csv.text()).toContain('visible_movement');
    const detail = page.getByRole('link', { name: 'Chi tiết' }).first();
    if (await detail.count()) await expect(detail).toHaveAttribute('href', new RegExp(`^${base}/accounts/\\d+$`));
});
