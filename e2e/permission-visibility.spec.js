import { expect, test } from '@playwright/test';
import { login, setLanguage } from './support.js';

function waitForAction(page, urlPart, method) {
    return page.waitForResponse(
        (response) => response.url().includes(urlPart) && response.request().method() === method,
        { timeout: 20000 },
    );
}

async function loginAs(page, email) {
    if (await page.getByTestId('user-menu').count()) {
        await page.getByTestId('user-menu').click();
        const logoutResponse = waitForAction(page, '/logout', 'POST');
        await page.getByTestId('user-menu-logout').click();
        await logoutResponse;
        await page.waitForURL('**/login');
    }

    await page.context().clearCookies();
    await page.goto('/login');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill('password');
    const response = waitForAction(page, '/login', 'POST');
    await page.locator('button[type="submit"]').click();
    await response;
    await page.waitForURL('**/personal/finance');
    await expect(page.getByTestId('user-menu')).toContainText(email);
}

async function createRestrictedUser(page, suffix) {
    const roleName = `visibility-${suffix}`;
    const email = `${roleName}@example.test`;

    await page.goto('/settings/roles');
    await page.getByTestId('role-add-action').click();
    const roleForm = page.getByTestId('role-form-modal');
    await roleForm.locator('#role-name').fill(roleName);
    await roleForm.locator('#role-display-name').fill(`Visibility ${suffix}`);
    await roleForm.getByTestId('permission-dashboard.view').check();
    await roleForm.getByTestId('permission-transactions.view').check();
    await expect(roleForm.getByTestId('category-scope-tree')).toHaveCount(0);
    const roleResponse = waitForAction(page, '/settings/roles', 'POST');
    await roleForm.getByTestId('modal-primary-action').click();
    await roleResponse;

    await page.goto('/settings/users');
    await page.getByTestId('user-add-action').click();
    const userForm = page.getByTestId('user-form-modal');
    await userForm.locator('#user-name').fill(`Visibility ${suffix}`);
    await userForm.locator('#user-email').fill(email);
    await userForm.locator('#user-password').fill('password');
    await userForm.getByLabel(roleName, { exact: true }).check();
    const userResponse = waitForAction(page, '/settings/users', 'POST');
    await userForm.getByTestId('modal-primary-action').click();
    await userResponse;

    return email;
}

test('restricted role only sees permitted navigation pages and actions', async ({ page }) => {
    await login(page);
    const email = await createRestrictedUser(page, Date.now());
    await loginAs(page, email);

    await expect(page.getByTestId('nav-link-personal-finance')).toBeVisible();
    await expect(page.getByTestId('nav-link-personal-transactions')).toBeVisible();
    await expect(page.getByTestId('quick-nav-menu')).toHaveCount(0);
    await expect(page.getByTestId('quick-create-menu')).toBeVisible();
    for (const key of ['settings', 'users', 'roles']) {
        await expect(page.getByTestId(`nav-link-${key}`)).toHaveCount(0);
    }

    await page.getByTestId('user-menu').click();
    await expect(page.getByTestId('user-menu-profile')).toHaveAttribute('href', '/settings/profile');
    await expect(page.getByTestId('user-menu-settings')).toHaveCount(0);
    await expect(page.getByTestId('user-menu-logout')).toBeVisible();

    const organization = await page.goto('/organizations/default-organization/transactions?create=expense');
    expect([403, 404]).toContain(organization.status());
    await page.goto('/personal/finance');

    await setLanguage(page, 'en');
    await expect(page.getByTestId('language-menu')).toContainText('EN');
});
