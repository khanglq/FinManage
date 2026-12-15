import { expect, test } from '@playwright/test';
import { csrfRequest, login, loginAs, setLanguage } from './support.js';

test('paused Project keeps screens readable and hides unavailable write actions', async ({ page }) => {
    test.setTimeout(120000);
    await login(page);
    const checks = [
        ['accounts', ['project-account-add-action', 'project-account-edit-', 'project-account-delete-']],
        ['budgets', ['project-budget-add-action', 'project-budget-edit-', 'project-budget-delete-']],
        ['goals', ['project-goal-add-action', 'project-goal-deposit-', 'project-goal-edit-', 'project-goal-delete-']],
        ['categories', ['project-category-add-action', 'project-sub-category-add-action', 'project-category-edit-', 'project-category-delete-', 'sub-category-add-child-', 'sub-category-edit-', 'sub-category-delete-']],
        ['members', ['project-member-add-action', 'project-member-edit-', 'project-member-delete-', 'project-invitation-resend-', 'project-invitation-revoke-']],
        ['roles', ['project-role-add-action', 'project-role-edit-', 'project-role-delete-']],
    ];
    for (const [screen, actions] of checks) {
        const response = await page.goto(`/projects/FACTORY-A/${screen}`);
        expect.soft(response.status(), screen).toBe(200);
        await expect(page.getByTestId('project-scope-read-only'), screen).toBeVisible({ timeout: 3000 });
        await expect(page.getByTestId('quick-create-menu'), screen).toHaveCount(0);
        for (const action of actions) {
            await expect.soft(page.locator(`[data-testid^="${action}"]`), `${screen}: ${action}`).toHaveCount(0, { timeout: 3000 });
        }
    }
});

test('active Project and Organization category tree retain their available actions', async ({ page }) => {
    test.setTimeout(120000);
    await login(page);
    const checks = [
        ['accounts', 'project-account-add-action'],
        ['budgets', 'project-budget-add-action'],
        ['goals', 'project-goal-add-action'],
        ['categories', 'project-category-add-action'],
        ['members', 'project-member-add-action'],
        ['roles', 'project-role-add-action'],
    ];
    for (const [screen, action] of checks) {
        const response = await page.goto(`/projects/E2E-1783143216030/${screen}`);
        expect(response.status(), screen).toBe(200);
        await expect(page.getByTestId('project-scope-read-only'), screen).toHaveCount(0);
        await expect(page.getByTestId('quick-create-menu'), screen).toBeVisible();
        await expect(page.getByTestId(action), screen).toBeVisible();
    }
    await loginAs(page, 'user@example.test');
    await page.goto('/organizations/default-organization/categories');
    await expect(page.locator('[data-testid^="sub-category-edit-"]').first()).toBeVisible();
});

test('active Project with an archived Organization is read-only', async ({ page }) => {
    const code = process.env.E2E_ARCHIVED_PARENT_PROJECT_CODE || 'E2E-PARENT-ARCH-20261206-01';
    const name = `E2E blocked archived parent ${Date.now()}`;
    await login(page);
    const response = await page.goto(`/projects/${code}/accounts`);
    expect(response.status()).toBe(200);
    const props = await page.evaluate(() => JSON.parse(document.querySelector('script[data-page="app"]').textContent).props);
    expect(props.project.status).toBe('active');
    expect(props.activeScope.writable).toBe(false);
    await setLanguage(page, 'vi');
    await expect(page.getByTestId('project-scope-read-only')).toContainText('Vùng dự án hoặc tổ chức cha không hoạt động');
    await setLanguage(page, 'en');
    await expect(page.getByTestId('project-scope-read-only')).toContainText('project workspace or its organization is inactive');
    await expect(page.getByTestId('project-account-add-action')).toHaveCount(0);
    await expect(page.getByTestId('quick-create-menu')).toHaveCount(0);
    const write = await csrfRequest(page, 'POST', `/projects/${code}/accounts`, {
        form: { name, opening_balance: '0.000', type: 'cash', currency: 'VND', is_active: '1' },
    });
    expect(write.status()).toBe(404);
    await page.reload();
    await expect(page.getByRole('row').filter({ hasText: name })).toHaveCount(0);
});
