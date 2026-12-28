import { expect, test } from '@playwright/test';
import { login, loginAs } from './support.js';

function waitForAction(page, urlSuffix, method) {
    return page.waitForResponse(
        (response) => response.url().includes(urlSuffix) && response.request().method() === method,
        { timeout: 20000 },
    );
}

test.beforeEach(async ({ page }) => {
    await login(page);
});

test('personal dashboard shows finance summary and workspace actions', async ({ page }) => {
    await expect(page).toHaveURL(/\/personal\/finance$/);
    await expect(page.getByTestId('page-scope-context')).toContainText(/Personal|Cá nhân/i);
    await expect(page.locator('a[href="/personal/finance/transactions"]').first()).toBeVisible();
    await expect(page.locator('a[href="/personal/finance/accounts"]').first()).toBeVisible();
    await expect(page.locator('a[href="/personal/finance/categories"]').first()).toBeVisible();
});

test('creates and edits an organization expense and can cancel voiding it', async ({ page }) => {
    const name = `E2E expense ${process.env.E2E_DELETE_FIXTURE_SUFFIX || Date.now()}`;
    const updatedName = `${name} updated`;
    const base = '/organizations/default-organization/transactions';

    await loginAs(page, 'user@example.test');
    await page.goto(base);
    await page.getByTestId('organization-transaction-add').click();
    const form = page.getByTestId('organization-transaction-form');
    for (const field of ['account', 'category']) {
        const select = form.locator(`#organization-transaction-${field}`);
        await select.selectOption(await select.locator('option').nth(1).getAttribute('value'));
    }
    await form.locator('#organization-transaction-name').fill(name);
    await form.locator('#organization-transaction-amount').fill('123000');
    await form.locator('#organization-transaction-date').fill('2026-08-05');
    const createResponse = waitForAction(page, base, 'POST');
    await form.getByTestId('modal-primary-action').click();
    expect((await createResponse).status()).toBeLessThan(400);

    await expect(form).toHaveCount(0);
    await page.locator('#organization-filter-search').fill(name);
    const filterResponse = waitForAction(page, base, 'GET');
    await page.getByTestId('organization-transaction-filters').getByRole('button', { name: /^(Filter|Lọc)$/ }).click();
    await filterResponse;

    let row = page.getByRole('row').filter({ hasText: name });
    await expect(row).toBeVisible();

    await row.locator('[data-testid^="organization-transaction-edit-"]').click();
    const editForm = page.getByTestId('organization-transaction-form');
    await editForm.locator('#organization-transaction-name').fill(updatedName);
    const updateResponse = waitForAction(page, `${base}/`, 'POST');
    await editForm.getByTestId('modal-primary-action').click();
    expect((await updateResponse).status()).toBeLessThan(400);
    await expect(editForm).toHaveCount(0);

    await page.locator('#organization-filter-search').fill(updatedName);
    await page.getByTestId('organization-transaction-filters').getByRole('button', { name: /^(Filter|Lọc)$/ }).click();
    row = page.getByRole('row').filter({ hasText: updatedName });
    await expect(row).toBeVisible();
    await row.locator('[data-testid^="organization-transaction-void-"]').click();
    const deleteDialog = page.getByTestId('confirm-dialog');
    await expect(deleteDialog).toBeVisible();
    await deleteDialog.getByTestId('confirm-dialog-cancel').click();
    await expect(deleteDialog).toHaveCount(0);
    await expect(row).toBeVisible();
});

test('marks an upcoming expense as paid', async ({ page }) => {
    const name = `E2E upcoming expense ${Date.now()}`;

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

    const createResponse = waitForAction(page, '/transactions', 'POST');
    await form.getByTestId('modal-primary-action').click();
    await createResponse;
    await expect(page.getByTestId('toast-stack')).toBeVisible({ timeout: 15000 });
    const row = page.getByRole('row').filter({ hasText: name });
    await expect(row).toBeVisible();

    const payButton = row.locator('[data-testid^="organization-transaction-pay-"]');
    await expect(payButton).toBeVisible();
    await payButton.click();
    const payDialog = page.getByTestId('schedule-payment-dialog');
    await expect(payDialog).toBeVisible();
    const payResponse = waitForAction(page, '/pay', 'POST');
    await payDialog.getByTestId('modal-primary-action').click();
    await payResponse;
    await expect(page.getByTestId('toast-stack')).toBeVisible({ timeout: 15000 });
    await expect(row).toHaveCount(0);
});

test('calendar and monthly reports render seeded data', async ({ page }) => {
    await loginAs(page, 'user@example.test');
    await page.clock.setFixedTime(new Date('2026-07-15T12:00:00Z'));
    await page.goto('/organizations/default-organization/calendar');
    await expect(page.locator('.fc')).toBeVisible();
    await expect(page.locator('.fc-event').first()).toBeVisible();

    await page.goto('/organizations/default-organization/reports/monthly');
    await expect(page.locator('.monthly-report-table')).toBeVisible();
});

test('admin creates and removes a managed user', async ({ page }) => {
    const email = `managed-${process.env.E2E_DELETE_FIXTURE_SUFFIX || Date.now()}@example.test`;

    await page.goto('/settings/users');
    await page.getByTestId('user-add-action').click();
    const form = page.getByTestId('user-form-modal');
    await form.locator('#user-name').fill('E2E Managed User');
    await form.locator('#user-email').fill(email);
    await form.locator('#user-password').fill('password');
    await form.getByLabel('user', { exact: true }).check();
    const createResponse = page.waitForResponse(
        (response) => response.url().endsWith('/settings/users') && response.request().method() === 'POST',
        { timeout: 15000 },
    );
    await form.getByTestId('modal-primary-action').click();
    await createResponse;

    await expect(page.getByTestId('toast-stack')).toBeVisible({ timeout: 15000 });
    const row = page.getByRole('row').filter({ hasText: email });
    await expect(row).toBeVisible();

    await row.locator('button.btn-outline-danger').click();
    const deleteDialog = page.getByTestId('confirm-dialog');
    await expect(deleteDialog).toBeVisible();
    const deleteResponse = waitForAction(page, '/settings/users/', 'DELETE');
    await deleteDialog.getByTestId('confirm-dialog-confirm').click();
    await deleteResponse;
    await expect(page.getByTestId('toast-stack')).toBeVisible({ timeout: 15000 });
    await expect(row).toHaveCount(0);
});
