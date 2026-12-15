import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test('Organization owner creates a role with an allowed category grant', async ({ page }) => {
    const name = `e2e-scope-${Date.now()}`;
    await loginAs(page, 'user@example.test');
    const base = '/organizations/default-organization/roles';
    expect((await page.goto(base)).status()).toBe(200);
    await page.getByTestId('organization-role-add-action').click();
    const form = page.getByTestId('organization-role-form-modal');
    await form.locator('#organization-role-name').fill(name);
    await form.locator('#organization-role-display-name').fill(name);
    await form.getByTestId('permission-transactions.view').check();
    const category = form.locator('[data-testid^="scope-category-"]:not(:disabled)').first();
    await expect(category).toBeVisible();
    const categoryTestId = await category.getAttribute('data-testid');
    await category.check();
    const created = page.waitForResponse(response => response.url().endsWith(base) && response.request().method() === 'POST');
    await form.getByTestId('modal-primary-action').click();
    expect((await created).status()).toBeLessThan(400);
    await expect(form).toHaveCount(0);
    const row = page.getByRole('row').filter({ hasText: name });
    await expect(row).toBeVisible();
    await row.locator('[data-testid^="organization-role-edit-"]').click();
    await expect(form.getByTestId(categoryTestId)).toBeChecked();
    await form.getByTestId('modal-cancel-action').click();
});
