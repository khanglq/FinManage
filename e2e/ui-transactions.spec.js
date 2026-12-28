import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

const base = '/organizations/default-organization/transactions';
test.beforeEach(async ({ page }) => {
    await loginAs(page, 'user@example.test');
    await setLanguage(page, 'vi');
    await page.goto(base);
});

async function openForm(page) {
    await page.getByTestId('organization-transaction-add').click();
    const form = page.getByTestId('organization-transaction-form');
    await expect(form).toBeVisible();
    return form;
}

async function selectFirst(form, id) {
    const select = form.locator(`#organization-transaction-${id}`);
    const value = await select.locator('option').nth(1).getAttribute('value');
    expect(value).toBeTruthy();
    await select.selectOption(value);
}

test('transaction workspace uses modal form and exposes filter table export actions', async ({ page }) => {
    await expect(page.getByTestId('organization-transaction-form')).toHaveCount(0);
    await expect(page.getByTestId('organization-transaction-filters')).toBeVisible();
    await expect(page.locator('table')).toBeVisible();
    await expect(page.getByTestId('organization-transaction-import')).toBeVisible();
    await expect(page.getByTestId('organization-transaction-export')).toBeVisible();
    for (const action of ['export-copy', 'export-pdf', 'export-print']) await expect(page.getByTestId(action)).toBeVisible();
    const filterActions = page.getByTestId('organization-transaction-filters').locator('.filter-actions .btn');
    await expect(filterActions).toHaveCount(2);
    for (const action of await filterActions.all()) await expect(action).toHaveCSS('white-space', 'nowrap');
    const form = await openForm(page);
    await expect(form.locator('label[for="organization-transaction-receipt"]').last()).toBeVisible();
    await expect(form.getByTestId('modal-primary-action')).toBeVisible();
    await form.getByTestId('modal-cancel-action').click();
    await page.getByTestId('organization-transaction-import').click();
    const wizard = page.getByTestId('organization-transaction-import-wizard');
    await expect(wizard.getByTestId('organization-transaction-import-wizard-preview')).toBeVisible();
    await expect(wizard.getByTestId('organization-transaction-import-wizard-commit')).toHaveCount(0);
});

test('transaction receipt link uses the receipt route and opens in a new tab', async ({ page }) => {
    const name = `E2E receipt link ${Date.now()}`;
    const form = await openForm(page);
    await selectFirst(form, 'account');
    await selectFirst(form, 'category');
    await form.locator('#organization-transaction-name').fill(name);
    await form.locator('#organization-transaction-amount').fill('123000');
    await form.locator('#organization-transaction-date').fill('2026-09-01');
    await form.locator('#organization-transaction-receipt').setInputFiles({ name: 'receipt.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n%EOF') });
    const created = page.waitForResponse(response => response.url().endsWith(base) && response.request().method() === 'POST');
    await form.getByTestId('modal-primary-action').click();
    expect((await created).status()).toBeLessThan(400);
    await expect(form).toHaveCount(0);
    const filters = page.getByTestId('organization-transaction-filters');
    await filters.locator('#organization-filter-search').fill(name);
    await filters.getByRole('button', { name: 'Lọc', exact: true }).click();
    const row = page.getByRole('row').filter({ hasText: name });
    await expect(row).toBeVisible();
    const receipt = row.locator('a[href*="/receipt"]').first();
    await expect(receipt).toHaveAttribute('href', /^\/organizations\/default-organization\/transactions\/\d+\/receipt$/);
    await expect(receipt).toHaveAttribute('target', '_blank');
    await expect(receipt).toHaveAttribute('rel', /noopener/);
});

test('transaction delete uses the themed confirmation modal', async ({ page }) => {
    const button = page.locator('[data-testid^="organization-transaction-void-"]').first();
    await expect(button).toBeVisible();
    await button.click();
    const dialog = page.getByTestId('confirm-dialog');
    await expect(dialog).toBeVisible();
    await dialog.getByTestId('confirm-dialog-cancel').click();
    await expect(dialog).toHaveCount(0);
});

test('transaction account and category searches filter visible labels', async ({ page }) => {
    const form = await openForm(page);
    for (const field of ['account', 'category']) {
        const options = form.locator(`#organization-transaction-${field} option`);
        const label = (await options.nth(1).innerText()).trim();
        await form.getByTestId(`organization-transaction-${field}-search`).fill(label);
        await expect(options.nth(1)).toHaveText(label);
        await form.getByTestId(`organization-transaction-${field}-search`).fill('no-match-4a918d');
        await expect(options).toHaveCount(1);
        await form.getByTestId(`organization-transaction-${field}-search`).clear();
    }
});

test('transaction form defaults to expense and updates categories when type changes', async ({ page }) => {
    const form = await openForm(page);
    const type = form.locator('#organization-transaction-type');
    await expect(type).toHaveValue('expense');
    const options = form.locator('#organization-transaction-category option');
    expect(await options.count()).toBeGreaterThan(1);
    await type.selectOption('income');
    await expect(form.locator('#organization-transaction-category')).toHaveValue('');
    expect(await options.count()).toBeGreaterThan(1);
});

test('category search can find an option from the end of a long list', async ({ page }) => {
    const form = await openForm(page);
    const options = form.locator('#organization-transaction-category option');
    expect(await options.count()).toBeGreaterThan(1);
    const last = options.last();
    const value = await last.getAttribute('value');
    const label = (await last.innerText()).trim();
    await form.getByTestId('organization-transaction-category-search').fill(label);
    await expect(options.last()).toHaveText(label);
    await form.locator('#organization-transaction-category').selectOption(value);
    await expect(form.locator('#organization-transaction-category')).toHaveValue(value);
});

test('pay upcoming uses the themed confirmation modal', async ({ page }) => {
    const name = `E2E confirmation ${Date.now()}`;

    await loginAs(page, 'user@example.test');
    await page.goto('/organizations/default-organization/transactions?type=upcoming_expense');
    await page.getByTestId('organization-transaction-add').click();

    const form = page.getByTestId('organization-transaction-form');
    await form.locator('#organization-transaction-account').selectOption(await form.locator('#organization-transaction-account option').nth(1).getAttribute('value'));
    await form.locator('#organization-transaction-category').selectOption(await form.locator('#organization-transaction-category option').nth(1).getAttribute('value'));
    await form.locator('#organization-transaction-name').fill(name);
    await form.locator('#organization-transaction-amount').fill('45000');
    await expect(form.locator('#organization-transaction-date')).toHaveCount(0);
    await form.locator('#organization-transaction-due').fill('2026-08-20');

    const createResponse = page.waitForResponse(
        (response) => response.url().endsWith('/transactions') && response.request().method() === 'POST',
        { timeout: 15000 },
    );
    await form.getByTestId('modal-primary-action').click();
    await createResponse;

    const row = page.getByRole('row').filter({ hasText: name });
    await expect(row).toBeVisible();
    const payButton = row.locator('[data-testid^="organization-transaction-pay-"]');
    await expect(payButton).toBeVisible();
    await payButton.click();

    const dialog = page.getByTestId('schedule-payment-dialog');
    await expect(dialog).toBeVisible();
    await expect(dialog.getByTestId('schedule-payment-account')).toBeVisible();
    await expect(dialog.getByTestId('modal-primary-action')).toBeVisible();
    await dialog.getByTestId('modal-cancel-action').click();
    await expect(dialog).toHaveCount(0);
});
