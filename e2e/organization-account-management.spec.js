import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

test('Organization owner creates an account and opens its scoped history', async ({ page }) => {
    const base = '/organizations/default-organization';
    const name = `E2E organization account ${Date.now()}`;
    await loginAs(page, 'user@example.test');
    await setLanguage(page, 'vi');
    expect((await page.goto(`${base}/accounts`)).status()).toBe(200);
    await page.getByTestId('account-add-action').click();
    const modal = page.getByTestId('account-form-modal');
    await modal.locator('#account-name').fill(name);
    await modal.locator('#account-opening-balance').fill('1000');
    const created = page.waitForResponse((item) => item.url().endsWith(`${base}/accounts`) && item.request().method() === 'POST');
    await modal.getByTestId('modal-primary-action').click();
    expect((await created).status()).toBeLessThan(400);
    await expect(modal).toHaveCount(0);
    const account = page.getByRole('link', { name, exact: true });
    await expect(account).toBeVisible();
    await expect(account).toHaveAttribute('href', new RegExp(`^${base}/accounts/\\d+$`));
    await account.click();
    await expect(page.getByText(name, { exact: true }).first()).toBeVisible();
    await expect(page.getByText(/Không có số tài khoản · Tiền mặt · VND/)).toBeVisible();
    await setLanguage(page, 'en');
    await expect(page.getByText(/No account number · Cash · VND/)).toBeVisible();
    await expect(page.getByRole('link', { name: /Danh sách|List/ }).first()).toHaveAttribute('href', `${base}/accounts`);
    await expect(page.getByRole('link', { name: /Xuất CSV|Export CSV/ })).toHaveCount(0);
});
