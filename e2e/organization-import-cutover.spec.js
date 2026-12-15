import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

test('Organization import wizard exposes the scoped CSV template', async ({ page }) => {
    await loginAs(page, 'user@example.test');
    await page.goto('/organizations/default-organization/transactions');
    await page.getByTestId('organization-transaction-import').click();
    const wizard = page.getByTestId('organization-transaction-import-wizard');
    const template = wizard.locator('a[href$="/transactions/import-template"]');
    await expect(template).toBeVisible();
    const path = await template.getAttribute('href');
    expect(path).toBe('/organizations/default-organization/transactions/import-template');
    const response = await page.request.get(path);
    expect(response.status()).toBe(200);
    expect(response.headers()['content-type']).toContain('text/csv');
    expect(await response.text()).toContain('account_id,sub_category_id,type,name,amount,transaction_date,due_date,reference,description');
});

test('Organization CSV import refreshes filtered totals after commit', async ({ page }) => {
    test.setTimeout(120000);
    await loginAs(page, 'user@example.test');
    await setLanguage(page, 'vi');
    const base = '/organizations/default-organization/transactions';
    const name = `E2E scoped CSV ${Date.now()}`;
    await page.goto(base);
    await page.getByTestId('organization-transaction-add').click();
    const form = page.getByTestId('organization-transaction-form');
    const account = await form.locator('#organization-transaction-account option').nth(1).getAttribute('value');
    const category = await form.locator('#organization-transaction-category option').nth(1).getAttribute('value');
    await form.getByTestId('modal-cancel-action').click();
    const filters = page.getByTestId('organization-transaction-filters');
    await filters.locator('#organization-filter-search').fill(name);
    await filters.getByRole('button', { name: 'Lọc', exact: true }).click();
    await expect(page.locator('tbody tr')).toHaveCount(0);
    await page.getByTestId('organization-transaction-import').click();
    const wizard = page.getByTestId('organization-transaction-import-wizard');
    const csv = `account_id,sub_category_id,type,name,amount,transaction_date,due_date,reference,description\n${account},${category},expense,${name},1000,2026-12-01,,,\n`;
    await wizard.locator('input[type=file]').setInputFiles({ name: 'scoped.csv', mimeType: 'text/csv', buffer: Buffer.from(csv) });
    await wizard.getByTestId('organization-transaction-import-wizard-preview').click();
    await expect(wizard.getByTestId('organization-transaction-import-wizard-commit')).toBeVisible();
    await wizard.getByTestId('organization-transaction-import-wizard-commit').click();
    await expect(wizard).toContainText('Đã nhập thành công');
    await expect(page.getByTestId('organization-transaction-summary').first()).toContainText('1.000');
    await expect(page.getByRole('row').filter({ hasText: name })).toBeVisible();
});
