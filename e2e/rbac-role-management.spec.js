import { expect, test } from '@playwright/test';
import { login } from './support.js';

function waitForAction(page, urlPart, method) {
    return page.waitForResponse(
        (response) => response.url().includes(urlPart) && response.request().method() === method,
        { timeout: 20000 },
    );
}

async function loginAs(page, email, password = 'password') {
    await page.context().clearCookies();
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(password);

    const loginResponse = page.waitForResponse(
        (response) => response.url().endsWith('/login') && response.request().method() === 'POST',
        { timeout: 15000 },
    );

    await page.locator('button[type="submit"]').click();
    await loginResponse;
    await page.waitForLoadState('networkidle');
}

async function createMonthlyReportRole(page, suffix) {
    const roleName = `rbac-monthly-${suffix}`;
    const displayName = `RBAC Monthly ${suffix}`;

    await page.goto('/settings/roles');
    await expect(page.getByTestId('role-add-action')).toBeVisible();
    await page.getByTestId('role-add-action').click();

    const form = page.getByTestId('role-form-modal');
    await expect(form).toBeVisible();
    await expect(form.getByTestId('permission-matrix')).toBeVisible();
    await expect(form.getByTestId('category-scope-tree')).toHaveCount(0);

    await form.locator('#role-name').fill(roleName);
    await form.locator('#role-display-name').fill(displayName);
    await form.getByTestId('permission-reports.view').check();
    await form.getByTestId('permission-reports.monthly.view').check();
    await form.getByTestId('permission-reports.accounts.view').check();

    const createResponse = waitForAction(page, '/settings/roles', 'POST');
    await form.getByTestId('modal-primary-action').click();
    await createResponse;

    await expect(page.getByRole('row').filter({ hasText: roleName })).toBeVisible();

    return { roleName, displayName };
}

async function createUserWithRole(page, suffix, roleName) {
    const email = `rbac-monthly-${suffix}@example.test`;

    await page.goto('/settings/users');
    await page.getByTestId('user-add-action').click();

    const form = page.getByTestId('user-form-modal');
    await expect(form).toBeVisible();
    await form.locator('#user-name').fill(`RBAC Monthly ${suffix}`);
    await form.locator('#user-email').fill(email);
    await form.locator('#user-password').fill('password');
    await form.getByLabel(roleName, { exact: true }).check();

    const createResponse = waitForAction(page, '/settings/users', 'POST');
    await form.getByTestId('modal-primary-action').click();
    await createResponse;

    await expect(page.getByRole('row').filter({ hasText: email })).toBeVisible();

    return email;
}

test.beforeEach(async ({ page }) => {
    await login(page);
});

test('system report permissions do not grant organization access', async ({ page }) => {
    const suffix = Date.now();
    const { roleName } = await createMonthlyReportRole(page, suffix);
    const email = await createUserWithRole(page, suffix, roleName);

    await loginAs(page, email);
    const accounts = await page.goto('/organizations/default-organization/reports/accounts');
    expect([403, 404]).toContain(accounts.status());
    const report = await page.goto('/organizations/default-organization/reports/monthly');
    expect([403, 404]).toContain(report.status());
    const organization = await page.goto('/organizations/default-organization');
    expect([403, 404]).toContain(organization.status());
});
