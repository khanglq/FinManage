import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

test('receipt detach confirmation can be cancelled without changing receipt', async ({ page }) => {
    await loginAs(page, 'user@example.test');
    await setLanguage(page, 'vi');
    const base = '/organizations/default-organization/transactions';
    await page.goto(`${base}?search=E2E%20receipt%20link%201796547616179`);
    const row = page.getByRole('row').filter({ hasText: 'E2E receipt link 1796547616179' });
    await expect(row).toHaveCount(1);
    await expect(row.getByRole('link', { name: 'Biên lai' })).toBeVisible();
    await row.getByTestId('organization-transaction-detach-receipt-2168').click();
    const dialog = page.getByTestId('confirm-dialog');
    await expect(dialog).toContainText('Dữ liệu biên lai vẫn được lưu');
    await dialog.getByTestId('confirm-dialog-cancel').click();
    await expect(dialog).toHaveCount(0);
    await expect(row.getByRole('link', { name: 'Biên lai' })).toBeVisible();
    await page.reload();
    await expect(row.getByRole('link', { name: 'Biên lai' })).toBeVisible();
});
