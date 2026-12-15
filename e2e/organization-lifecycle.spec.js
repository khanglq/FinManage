import { expect, test } from '@playwright/test';
import { login, setLanguage } from './support.js';

test('owner archives and restores an Organization while its child is read-only', async ({ page }) => {
    test.setTimeout(150000);
    await login(page);
    await setLanguage(page, 'vi');
    const org = '/organizations/E2E-LIFECYCLE-20261207';
    const project = '/projects/E2E-LIFECYCLE-CHILD-20261207';
    expect((await page.goto(`${org}/settings`)).status()).toBe(200);
    const toggle = page.getByTestId('organization-settings-toggle');
    await expect(toggle).toContainText('Lưu trữ');
    await toggle.click();
    await expect(page.getByTestId('confirm-dialog')).toBeVisible();
    await page.getByTestId('confirm-dialog-confirm').click();
    await expect(toggle).toContainText('Khôi phục');

    expect((await page.goto(org)).status()).toBe(200);
    await expect(page.getByTestId('organization-create-project-link')).toHaveCount(0);
    await expect(page.getByTestId('organization-mapping-link')).toHaveCount(0);

    expect((await page.goto(`${org}/transactions`)).status()).toBe(200);
    await expect(page.getByTestId('organization-transaction-add')).toHaveCount(0);
    await expect(page.getByTestId('organization-transaction-import')).toHaveCount(0);
    expect((await page.goto(`${project}/transactions`)).status()).toBe(200);
    await expect(page.getByTestId('project-transactions-read-only')).toBeVisible();
    await expect(page.getByTestId('project-transaction-add-action')).toHaveCount(0);
    await expect(page.getByTestId('project-transaction-import-action')).toHaveCount(0);
    expect((await page.goto('/projects')).status()).toBe(200);
    const projectRow = page.getByTestId('project-row-32');
    await expect(projectRow).toBeVisible();
    await expect(projectRow.getByTestId('project-edit-32')).toHaveCount(0);
    await expect(projectRow.getByTestId('project-delete-32')).toHaveCount(0);

    expect((await page.goto(`${org}/settings`)).status()).toBe(200);
    await page.getByTestId('organization-settings-toggle').click();
    await page.getByTestId('confirm-dialog-confirm').click();
    await expect(page.getByTestId('organization-settings-toggle')).toContainText('Lưu trữ');
    await page.goto(org);
    await expect(page.getByTestId('organization-create-project-link')).toBeVisible();
    expect((await page.goto(`${project}/transactions`)).status()).toBe(200);
    await expect(page.getByTestId('project-transaction-add-action')).toBeVisible();
    expect((await page.goto('/projects')).status()).toBe(200);
    await expect(page.getByTestId('project-edit-32')).toBeVisible();
});
