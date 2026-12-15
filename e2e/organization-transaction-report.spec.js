import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

test('Organization transaction report keeps filtering and actions in its scope', async ({ page }) => {
    await loginAs(page, 'user@example.test');
    await setLanguage(page, 'vi');
    const base = '/organizations/default-organization';
    expect((await page.goto(`${base}/reports/transactions`)).status()).toBe(200);
    const firstRow = page.getByTestId('transaction-table').locator('tbody tr').first();
    await expect(firstRow).toBeVisible();
    const receipt = firstRow.locator(`a[href^="${base}/transactions/"][href$="/receipt"]`);
    if (await receipt.count()) await expect(receipt).toHaveAttribute('href', new RegExp(`^${base}/transactions/\\d+/receipt$`));
    const edit = firstRow.getByRole('button', { name: 'Sửa' });
    await expect(edit).toBeVisible();
    await edit.click();
    await expect(page.getByTestId('transaction-form-modal')).toBeVisible();
    await page.getByTestId('modal-cancel-action').click();
    const filters = page.getByTestId('transaction-filter-bar');
    await filters.locator('#filter-search').fill('unlikely-org-report-4a918d');
    await filters.getByRole('button', { name: 'Lọc dữ liệu', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`${base}/reports/transactions\\?.*search=unlikely-org-report-4a918d`));
    const csv = page.getByTestId('export-csv');
    await expect(csv).toHaveAttribute('href', new RegExp(`^${base}/reports/export/transactions\\?`));
    const response = await page.request.get(await csv.getAttribute('href'));
    expect(response.status()).toBe(200);
    expect((await response.text()).trim().split(/\r?\n/)).toHaveLength(1);
});
