import { expect, test } from '@playwright/test';
import { login, loginAs, setLanguage } from './support.js';

test('dev exposes operational inventories only to the administrator and Organization settings to its owner', async ({ page }) => {
    test.setTimeout(150000);
    await login(page);
    await setLanguage(page, 'vi');
    for (const [path, testId] of [
        ['/admin/scopes', 'admin-scope-table'], ['/admin/invitations', 'admin-invitation-table'],
        ['/admin/audit-log', 'admin-audit-table'], ['/admin/data-quality', 'admin-data-quality-table'],
    ]) {
        expect((await page.goto(path)).status(), path).toBe(200);
        await expect(page.getByTestId(testId)).toBeVisible();
    }
    await expect(page.getByTestId('quality-scopes-without-project')).toHaveText('0');
    await loginAs(page, 'user@example.test');
    for (const path of ['/admin/scopes', '/admin/invitations', '/admin/audit-log', '/admin/data-quality']) {
        expect((await page.goto(path)).status(), path).toBe(403);
    }
    expect((await page.goto('/organizations/default-organization/settings')).status()).toBe(200);
    await expect(page.getByTestId('organization-settings-toggle')).toBeVisible();
});
