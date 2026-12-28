import { expect, test } from '@playwright/test';
import { login, selectAppOption } from './support.js';

test.setTimeout(180000);

async function waitForAction(page, urlPart, method) {
    const response = await page.waitForResponse(
        (response) => response.url().includes(urlPart) && response.request().method() === method,
        { timeout: 60000 },
    );

    expect(response.status()).toBeLessThan(400);

    return response;
}

async function dismissToast(page) {
    const toast = page.getByTestId('toast-stack');

    if (await toast.isVisible().catch(() => false)) {
        await toast.locator('button').first().click();
        await expect(toast).toHaveCount(0);
    }
}

test.beforeEach(async ({ page }) => {
    await login(page);
});

test('project workspace creates scoped master data and a local-category transaction', async ({ page }) => {
    const suffix = Date.now();
    const projectName = `E2E Project ${suffix}`;
    const projectCode = `E2E-${suffix}`;
    const accountName = `E2E Project Wallet ${suffix}`;
    const categoryName = `E2E Project Spend ${suffix}`;
    const subCategoryName = `E2E Materials ${suffix}`;
    const transactionName = `E2E project transaction ${suffix}`;

    await page.goto('/projects');
    await page.getByTestId('project-create-action').click();

    const projectForm = page.getByTestId('project-form-modal');
    await expect(projectForm).toBeVisible();
    await projectForm.locator('#project-organization').selectOption({ label: 'Default Organization (default-organization)' });
    await projectForm.locator('#project-name').fill(projectName);
    await projectForm.locator('#project-code').fill(projectCode);
    await projectForm.locator('#project-description').fill('E2E project workspace smoke');
    await projectForm.locator('#project-starts-at').fill('2026-07-01');
    await projectForm.locator('#project-ends-at').fill('2026-12-31');

    await projectForm.getByTestId('modal-primary-action').click();
    await expect(projectForm.getByTestId('scope-creation-review')).toBeVisible();
    const createProjectResponse = waitForAction(page, '/projects', 'POST');
    await projectForm.getByTestId('modal-primary-action').click();
    await createProjectResponse;
    await expect(projectForm).toHaveCount(0, { timeout: 60000 });
    await dismissToast(page);
    await expect(page.getByRole('row').filter({ hasText: projectName })).toBeVisible();

    await page.getByRole('link', { name: projectName }).click();
    await expect(page.getByTestId('project-dashboard-kpis')).toBeVisible();
    const projectPath = new URL(page.url()).pathname;

    await page.goto(`${projectPath}/accounts`);
    await page.getByTestId('project-account-add-action').click();
    const accountForm = page.getByTestId('project-account-form-modal');
    await expect(accountForm).toBeVisible();
    await accountForm.locator('#project-account-name').fill(accountName);
    await accountForm.locator('#project-account-opening-balance').fill('1000000.000');

    const createAccountResponse = waitForAction(page, `${projectPath}/accounts`, 'POST');
    await accountForm.getByTestId('modal-primary-action').click();
    await createAccountResponse;
    await expect(accountForm).toHaveCount(0, { timeout: 60000 });
    await dismissToast(page);
    await expect(page.getByRole('row').filter({ hasText: accountName })).toBeVisible();

    await page.goto(`${projectPath}/categories`);
    const addProjectCategoryAction = page.getByTestId('project-category-add-action');
    await expect(addProjectCategoryAction).toBeVisible({ timeout: 60000 });
    await addProjectCategoryAction.click();
    const categoryForm = page.getByTestId('project-category-form-modal');
    await expect(categoryForm).toBeVisible();
    await categoryForm.locator('#project-category-name').fill(categoryName);

    const createCategoryResponse = waitForAction(page, `${projectPath}/categories`, 'POST');
    await categoryForm.getByTestId('modal-primary-action').click();
    await createCategoryResponse;
    await expect(categoryForm).toHaveCount(0, { timeout: 60000 });
    await dismissToast(page);
    await expect(page.getByText(categoryName)).toBeVisible();

    await page.getByTestId('project-sub-category-add-action').click();
    const subCategoryForm = page.getByTestId('project-sub-category-form-modal');
    await expect(subCategoryForm).toBeVisible();
    await selectAppOption(page, 'project-sub-category-parent-select', categoryName);
    await subCategoryForm.locator('#project-sub-category-name').fill(subCategoryName);

    const createSubCategoryResponse = waitForAction(page, `${projectPath}/sub-categories`, 'POST');
    await subCategoryForm.getByTestId('modal-primary-action').click();
    await createSubCategoryResponse;
    await expect(subCategoryForm).toHaveCount(0, { timeout: 60000 });
    await dismissToast(page);
    await expect(page.getByText(subCategoryName)).toBeVisible();

    await page.goto(`${projectPath}/transactions`);
    await page.getByTestId('project-transaction-add-action').click();
    const transactionForm = page.getByTestId('project-transaction-form-modal');
    await expect(transactionForm).toBeVisible();
    await selectAppOption(page, 'project-transaction-account-select', accountName);
    await selectAppOption(page, 'project-transaction-project-category-select', subCategoryName);
    await transactionForm.locator('#project-transaction-name').fill(transactionName);
    await transactionForm.locator('#project-transaction-amount').fill('125000.000');
    await transactionForm.locator('#project-transaction-date').fill('2026-08-15');

    const createTransactionResponse = waitForAction(page, `${projectPath}/transactions`, 'POST');
    await transactionForm.getByTestId('modal-primary-action').click();
    await createTransactionResponse;
    await expect(transactionForm).toHaveCount(0, { timeout: 60000 });
    await dismissToast(page);

    const transactionRow = page.getByRole('row').filter({ hasText: transactionName });
    await expect(transactionRow).toBeVisible();
    await expect(transactionRow).toContainText(subCategoryName);

    await page.goto(projectPath);
    await expect(page.getByTestId('project-dashboard-kpis')).toBeVisible();
    await expect(page.getByTestId('project-dashboard-common-category-breakdown')).toHaveCount(0);
    await expect(page.getByTestId('project-dashboard-project-category-breakdown')).toBeVisible();
});
