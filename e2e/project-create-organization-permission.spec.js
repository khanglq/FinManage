import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test('project creation lists the organization only for a scoped creator', async ({ page }) => {
    const forbiddenOrganization = process.env.E2E_ADMIN_FORBIDDEN_ORG || 'default-organization';
    await loginAs(page, 'admin@example.test');
    expect((await page.goto('/projects')).status()).toBe(200);
    const add = page.getByTestId('project-create-action');
    if (await add.count()) {
        await add.click();
        await expect(page.locator('#project-organization option', { hasText: forbiddenOrganization })).toHaveCount(0);
    }

    await loginAs(page, 'user@example.test');
    expect((await page.goto('/projects?create=1&organization_code=default-organization')).status()).toBe(200);
    await expect(page.getByTestId('project-form-modal')).toBeVisible();
    await expect(page.locator('#project-organization option:checked')).toContainText('default-organization');
});
