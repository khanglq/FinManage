import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test('owner can find and restore an archived Organization even without a scoped role', async ({ page }) => {
    test.setTimeout(120000);
    await loginAs(page, 'e2e-owner-recovery@example.test');
    await page.getByTestId('scope-switcher-trigger').click();
    const entry = page.getByTestId('scope-switcher').getByRole('link', { name: /E2E tổ chức cần khôi phục/ });
    await expect(entry).toHaveAttribute('href', '/organizations/E2E-OWNER-RECOVERY-20261207/settings');
    await entry.click();
    await expect(page.getByTestId('organization-settings-toggle')).toContainText('Khôi phục');
    await page.getByTestId('organization-settings-toggle').click();
    await page.getByTestId('confirm-dialog-confirm').click();
    await expect(page.getByTestId('organization-settings-toggle')).toContainText('Lưu trữ');
    expect((await page.goto('/organizations/E2E-OWNER-RECOVERY-20261207/transactions')).status()).toBe(404);
});
