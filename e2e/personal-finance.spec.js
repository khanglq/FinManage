import { expect, test } from '@playwright/test';
import { loginAs, selectAppOption } from './support.js';

const today = '2026-07-05';

test.describe('personal finance management', () => {
    test.setTimeout(120000);

    test('E2E-PERS-001 - Authenticated User Can Open Personal Finance Without RBAC', async ({ page }) => {
        await loginAs(page, 'user@example.test');
        await expect(page).toHaveURL(/\/personal\/finance$/);
        await expect(page.getByTestId('nav-group-personal-workspace')).toBeVisible();
        await expect(page.getByTestId('nav-link-personal-finance')).toBeVisible();

        await expect(page.getByTestId('app-shell')).toContainText(/Personal finance|Tài chính cá nhân/i);
    });

    test('E2E-PERS-002 - User Creates Private Account Category And Transaction', async ({ page }) => {
        const suffix = process.env.E2E_DELETE_FIXTURE_SUFFIX || uniqueSuffix();
        const accountName = `E2E Personal Wallet ${suffix}`;
        const categoryName = `E2E Personal Food ${suffix}`;
        const subCategoryName = `Lunch ${suffix}`;
        const transactionName = `E2E Personal Lunch ${suffix}`;

        await loginAs(page, 'user@example.test');
        await createPersonalAccount(page, accountName);
        await createPersonalCategory(page, categoryName);
        await createPersonalSubCategory(page, categoryName, subCategoryName);
        await createPersonalTransaction(page, {
            accountName,
            subCategoryName,
            transactionName,
        });

        await page.goto(`/personal/finance/transactions?search=${encodeURIComponent(transactionName)}`);
        await expect(page.getByRole('row').filter({ hasText: transactionName })).toBeVisible();

        await page.goto('/organizations/default-organization/transactions');
        await expect(page.getByText(transactionName)).toHaveCount(0);

        await page.goto(`/personal/finance/transactions?search=${encodeURIComponent(transactionName)}`);
        const row = page.getByRole('row').filter({ hasText: transactionName });
        await row.getByTitle(/Hủy giao dịch|Void transaction/i).click();
        await page.getByTestId('confirm-dialog-confirm').click();
        await expect(row).toContainText(/Đã hủy|Voided/i);
        await expect(row.getByTitle(/Hủy giao dịch|Void transaction/i)).toHaveCount(0);
        await expect(row.getByTitle(/Sửa|Edit/i)).toHaveCount(0);
        await page.reload();
        await expect(row).toContainText(/Đã hủy|Voided/i);
    });

    test('personal transaction stays out of the same user organization', async ({ page }) => {
        const suffix = uniqueSuffix();
        const accountName = `E2E Personal Isolation Wallet ${suffix}`;
        const categoryName = `E2E Personal Isolation Category ${suffix}`;
        const subCategoryName = `Item ${suffix}`;
        const transactionName = `E2E Personal Isolation Transaction ${suffix}`;

        await loginAs(page, 'user@example.test');
        await createPersonalAccount(page, accountName);
        await createPersonalCategory(page, categoryName);
        await createPersonalSubCategory(page, categoryName, subCategoryName);
        await createPersonalTransaction(page, { accountName, subCategoryName, transactionName });
        await page.goto(`/personal/finance/transactions?search=${encodeURIComponent(transactionName)}`);
        await expect(page.getByRole('row').filter({ hasText: transactionName })).toBeVisible();

        const response = await page.goto(`/organizations/default-organization/transactions?search=${encodeURIComponent(transactionName)}`);
        expect(response.status()).toBe(200);
        await expect(page.getByRole('row').filter({ hasText: transactionName })).toHaveCount(0);

        await page.goto(`/personal/finance/transactions?search=${encodeURIComponent(transactionName)}`);
        await expect(page.getByRole('row').filter({ hasText: transactionName })).toBeVisible();
    });

    test('E2E-PERS-003 - Personal Data Is Isolated And Duplicate Category Names Are Allowed', async ({ page }) => {
        const suffix = uniqueSuffix();
        const categoryName = `E2E Shared Personal Category ${suffix}`;

        await loginAs(page, 'admin@example.test');
        await createPersonalCategory(page, categoryName);
        await expect(page.getByText(categoryName)).toBeVisible();

        await loginAs(page, 'user@example.test');
        await page.goto('/personal/finance/categories');
        await expect(page.getByText(categoryName)).toHaveCount(0);

        await createPersonalCategory(page, categoryName);
        await expect(page.getByText(categoryName)).toBeVisible();
    });
});

async function createPersonalAccount(page, accountName) {
    await page.goto('/personal/finance/accounts');
    await page.getByTestId('personal-account-add').click();

    const form = page.getByTestId('personal-account-form-modal');
    await expect(form).toBeVisible();
    await form.getByTestId('personal-account-name').fill(accountName);
    await form.getByTestId('personal-account-opening-balance').fill('100000.000');

    const response = waitForAction(page, '/personal/finance/accounts', 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
    await expect(form).toHaveCount(0, { timeout: 30000 });
    await expect(page.getByTestId('personal-account-table')).toContainText(accountName);
}

async function createPersonalCategory(page, categoryName) {
    await page.goto('/personal/finance/categories');
    await page.getByTestId('personal-category-add').click();

    const form = page.getByTestId('personal-category-form-modal');
    await expect(form).toBeVisible();
    await form.getByTestId('personal-category-name').fill(categoryName);

    const response = waitForAction(page, '/personal/finance/categories', 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
    await expect(form).toHaveCount(0, { timeout: 30000 });
    await expect(page.getByText(categoryName)).toBeVisible();
}

async function createPersonalSubCategory(page, categoryName, subCategoryName) {
    await page.goto('/personal/finance/categories');
    await page.getByTestId('personal-sub-category-add').click();

    const form = page.getByTestId('personal-sub-category-form-modal');
    await expect(form).toBeVisible();
    await selectAppOption(page, 'personal-sub-category-parent-select', categoryName);
    await form.getByTestId('personal-sub-category-name').fill(subCategoryName);

    const response = waitForAction(page, '/personal/finance/sub-categories', 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
    await expect(form).toHaveCount(0, { timeout: 30000 });
    await expect(page.getByText(subCategoryName)).toBeVisible();
}

async function createPersonalTransaction(page, { accountName, subCategoryName, transactionName }) {
    await page.goto('/personal/finance/transactions');
    await page.getByTestId('personal-transaction-add').click();

    const form = page.getByTestId('personal-transaction-form-modal');
    await expect(form).toBeVisible();
    await selectAppOption(page, 'personal-transaction-account-select', accountName);
    await selectAppOption(page, 'personal-transaction-sub-category-select', subCategoryName);
    await form.getByTestId('personal-transaction-name').fill(transactionName);
    await form.getByTestId('personal-transaction-amount').fill('75000.000');
    await form.locator('#personal-transaction-date').fill(today);

    const response = waitForAction(page, '/personal/finance/transactions', 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
    await expect(form).toHaveCount(0, { timeout: 30000 });
}

async function waitForAction(page, urlPart, method) {
    const response = await page.waitForResponse(
        (candidate) => candidate.url().includes(urlPart) && candidate.request().method() === method,
        { timeout: 30000 },
    );
    expect(response.status()).toBeLessThan(400);

    return response;
}

function uniqueSuffix() {
    return `${Date.now()}-${Math.floor(Math.random() * 1000)}`;
}
