import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

const organization = process.env.P02C_IMPORT_ORG;

test('a scoped CSV preview commits once through the organization interface', async ({ page }) => {
    test.skip(!organization, 'Requires an explicitly provisioned P02c import test organization.');
    test.setTimeout(120000);
    await loginAs(page, 'p01-owner@example.test');
    await setLanguage(page, 'vi');
    const name = `P02C Edge CSV ${Date.now()}`;
    await page.goto(`/organizations/${encodeURIComponent(organization)}/transactions`);
    await page.getByTestId('organization-transaction-add').click();
    const form = page.getByTestId('organization-transaction-form');
    const account = await form.locator('#organization-transaction-account option').nth(1).getAttribute('value');
    const category = await form.locator('#organization-transaction-category option').nth(1).getAttribute('value');
    expect(account).toBeTruthy();
    expect(category).toBeTruthy();
    await form.getByTestId('modal-cancel-action').click();
    const filters = page.getByTestId('organization-transaction-filters');
    await filters.locator('#organization-filter-search').fill(name);
    await filters.getByRole('button', { name: 'Lọc', exact: true }).click();
    await expect(page.locator('tbody tr')).toHaveCount(0);

    await page.getByTestId('organization-transaction-import').click();
    const wizard = page.getByTestId('organization-transaction-import-wizard');
    const csv = `account_id,sub_category_id,type,name,amount,transaction_date,due_date,reference,description\n${account},${category},expense,${name},1000,2026-12-01,,,\n`;
    await wizard.locator('input[type=file]').setInputFiles({ name: 'p02c-import.csv', mimeType: 'text/csv', buffer: Buffer.from(csv) });
    await wizard.getByTestId('organization-transaction-import-wizard-preview').click();
    await expect(wizard.getByTestId('organization-transaction-import-wizard-commit')).toBeVisible();
    await wizard.getByTestId('organization-transaction-import-wizard-commit').click();
    await expect(wizard).toContainText('Đã nhập thành công');
    await expect(page.getByTestId('organization-transaction-summary').first()).toContainText('1.000');
    await expect(page.getByRole('row').filter({ hasText: name })).toBeVisible();
});
