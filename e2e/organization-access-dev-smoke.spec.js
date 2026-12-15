import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

test('organization membership and roles open on dev in both languages', async ({ page }) => {
    await loginAs(page, 'user@example.test');
    await setLanguage(page, 'vi');
    const base = '/organizations/default-organization';
    expect((await page.goto(`${base}/members`)).status()).toBe(200);
    await expect(page.getByRole('heading', { name: 'Thành viên tổ chức' }).first()).toBeVisible();
    await expect(page.getByText('Chủ tổ chức').first()).toBeVisible();
    const nav = page.getByRole('complementary', { name: 'Điều hướng chính' });
    await expect(nav.locator(`a[href="${base}/members"]`)).toBeVisible();
    await expect(nav.locator(`a[href="${base}/roles"]`)).toBeVisible();
    expect((await page.goto(`${base}/roles`)).status()).toBe(200);
    await expect(page.getByTestId('organization-role-table')).toBeVisible();
    await setLanguage(page, 'en');
    await expect(page.getByText('Organization owner', { exact: true }).first()).toBeVisible();
    await page.goto(`${base}/members`);
    await expect(page.getByText('Organization owner', { exact: true }).first()).toBeVisible();
    await setLanguage(page, 'vi');
});
