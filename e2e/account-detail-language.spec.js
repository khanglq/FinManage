import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

test('account details localize the account type in Vietnamese and English', async ({ page }) => {
    await loginAs(page, 'user@example.test');
    await setLanguage(page, 'vi');
    expect((await page.goto('/organizations/default-organization/accounts/589')).status()).toBe(200);
    await expect(page.getByText(/Không có số tài khoản · Tiền mặt · VND/)).toBeVisible();
    await setLanguage(page, 'en');
    await expect(page.getByText(/No account number · Cash · VND/)).toBeVisible();
});

test('copied account rows use the selected language', async ({ page }) => {
    await page.addInitScript(() => {
        Object.defineProperty(navigator, 'clipboard', { value: { writeText: async (value) => { window.__copiedAccountRows = value; } } });
    });
    await loginAs(page, 'user@example.test');
    await setLanguage(page, 'vi');
    await page.goto('/organizations/default-organization/accounts');
    await page.getByTestId('export-copy').click();
    await expect.poll(() => page.evaluate(() => window.__copiedAccountRows)).toContain('Tiền mặt');
    await expect.poll(() => page.evaluate(() => window.__copiedAccountRows)).toContain('Đang dùng');
    await setLanguage(page, 'en');
    await page.getByTestId('export-copy').click();
    await expect.poll(() => page.evaluate(() => window.__copiedAccountRows)).toContain('Cash');
    await setLanguage(page, 'vi');
});
