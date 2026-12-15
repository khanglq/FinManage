import { expect, test } from '@playwright/test';
import { login, loginAs, setLanguage } from './support.js';

test('system administrator can filter operational inventories without exposing Personal content', async ({ page }) => {
    test.setTimeout(150000);
    await login(page);
    await setLanguage(page, 'vi');
    expect((await page.goto('/admin/scopes?type=personal&owner_id=1')).status()).toBe(200);
    const personal = page.getByTestId('admin-scope-table').locator('tbody tr').first();
    await expect(personal).toContainText('Vùng cá nhân');
    await expect(personal.locator('td').nth(2)).toHaveText('—');
    await expect(personal.locator('td').nth(3)).toHaveText('—');
    await setLanguage(page, 'en');
    await expect(page.getByTestId('admin-scope-table')).toContainText('Personal workspace');
    await setLanguage(page, 'vi');
    await page.getByTestId('admin-scope-type').selectOption('project');
    await page.getByTestId('admin-scope-filters').getByRole('button', { name: 'Lọc', exact: true }).click();
    await expect(page).toHaveURL(/type=project/);
    await expect(page.getByTestId('admin-scope-table')).toContainText('Vùng dự án');

    expect((await page.goto('/admin/invitations?scope_id=130&status=pending')).status()).toBe(200);
    await expect(page.getByTestId('admin-invitation-row-63')).toContainText('org-register-lifecycle-e2e@example.test');
    await expect(page.getByTestId('admin-invitation-row-63')).toContainText('Đang chờ');
    expect((await page.goto('/admin/audit-log?scope_id=130')).status()).toBe(200);
    await expect(page.getByTestId('admin-audit-table')).toContainText('Khôi phục tổ chức');
    await expect(page.getByTestId('admin-audit-table')).toContainText('Lưu trữ tổ chức');
    expect((await page.goto('/admin/data-quality')).status()).toBe(200);
    await expect(page.getByTestId('admin-data-quality-table')).toContainText('Trạng thái dự án không khớp');
    await expect(page.getByTestId('quality-scopes-without-project')).toHaveText(/^\d+$/);

    await loginAs(page, 'user@example.test');
    for (const path of ['/admin/scopes', '/admin/invitations', '/admin/audit-log', '/admin/data-quality']) {
        expect((await page.goto(path)).status(), path).toBe(403);
    }
});
