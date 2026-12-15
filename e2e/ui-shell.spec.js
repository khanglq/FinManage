import { expect, test } from '@playwright/test';
import { login, loginAs, setLanguage } from './support.js';

test.beforeEach(async ({ page }) => {
    await login(page);
});

test('authenticated shell has sidebar topbar and grouped navigation', async ({ page }) => {
    await expect(page.getByTestId('app-shell')).toBeVisible();
    await expect(page.getByTestId('app-sidebar')).toBeVisible();
    await expect(page.getByTestId('app-topbar')).toBeVisible();
    await expect(page.getByTestId('app-menu')).toBeVisible();
    await expect(page.getByTestId('page-header')).toBeVisible();

    await expect(page.getByTestId('scope-switcher')).toBeVisible();
    await expect(page.getByTestId('page-scope-context')).toContainText(/Personal|Cá nhân|Tài chính cá nhân/);
    await expect(page.getByTestId('nav-group-personal-workspace')).toBeVisible();
    await expect(page.getByTestId('nav-link-personal-transactions')).toBeVisible();
    await expect(page.getByTestId('nav-link-personal-reports')).toBeVisible();
    await expect(page.getByTestId('app-logo')).toBeVisible();
    await expect(page.getByTestId('app-logo')).toHaveAttribute('src', /\/upload\//);
    await expect(page.getByTestId('language-menu')).toBeVisible();
    await expect(page.locator('select[data-testid="language-selector"]')).toHaveCount(0);
    await expect(page.locator('.topbar-title')).toHaveCount(0);
});

test('topbar keeps scope switcher and scope-aware creation actions', async ({ page }) => {
    await expect(page.getByTestId('quick-nav-menu')).toHaveCount(0);
    await expect(page.getByTestId('scope-switcher-trigger')).toContainText(/Personal|Cá nhân|Tài chính cá nhân/);
    await expect(page.getByTestId('quick-create-menu')).toBeVisible();

    await page.getByTestId('quick-create-menu').click();
    await expect(page.getByTestId('quick-create-personal-income')).toHaveAttribute('href', /\/personal\/finance\/transactions\?create=income$/);
    await expect(page.getByTestId('quick-create-personal-expense')).toHaveAttribute('href', /\/personal\/finance\/transactions\?create=expense$/);
    await expect(page.getByTestId('quick-create-personal-account')).toHaveAttribute('href', /\/personal\/finance\/accounts\?create=1$/);
});

test('user menu contains profile settings and logout', async ({ page }) => {
    await page.getByTestId('user-menu').click();

    await expect(page.getByTestId('user-menu-profile')).toBeVisible();
    await expect(page.getByTestId('user-menu-settings')).toBeVisible();
    await expect(page.getByTestId('user-menu-logout')).toBeVisible();
    await expect(page.getByTestId('topbar-logout')).toHaveCount(0);

    await expect(page.getByTestId('user-menu-profile')).toHaveAttribute('href', /\/settings\/profile$/);
    await expect(page.getByTestId('user-menu-settings')).toHaveAttribute('href', /\/settings$/);
});

test('navigation active state follows the current Inertia page', async ({ page }) => {
    await page.getByTestId('nav-link-personal-transactions').click();
    await page.waitForURL('**/personal/finance/transactions');
    await expect(page.getByTestId('nav-link-personal-transactions')).toHaveClass(/active/);

    await page.getByTestId('nav-link-personal-accounts').click();
    await page.waitForURL('**/personal/finance/accounts');
    await expect(page.getByTestId('nav-link-personal-accounts')).toHaveClass(/active/);
});

test('personal reports sidebar marks the current workspace route active', async ({ page }) => {
    await page.goto('/personal/finance/reports');

    await expect(page.getByTestId('nav-link-personal-reports')).toHaveClass(/active/);
    await expect(page.getByTestId('nav-link-personal-finance')).not.toHaveClass(/active/);
    await expect(page.locator('[data-testid^="nav-link-"].active')).toHaveCount(1);
});

test('toast can be closed and auto hides after language change', async ({ page }) => {
    await page.waitForLoadState('networkidle');
    const currentLanguage = (await page.getByTestId('language-menu').innerText()).trim();
    const firstLanguage = currentLanguage.includes('EN') ? 'vi' : 'en';
    const secondLanguage = firstLanguage === 'en' ? 'vi' : 'en';

    await page.getByTestId('language-menu').click();
    await page.getByTestId(`language-option-${firstLanguage}`).click();

    await expect(page.getByTestId('toast-stack')).toBeVisible();
    await expect(page.getByTestId('toast-close-success')).toBeVisible();

    await page.getByTestId('toast-close-success').click();
    await expect(page.getByTestId('toast-stack')).toHaveCount(0);

    await page.getByTestId('language-menu').click();
    await page.getByTestId(`language-option-${secondLanguage}`).click();
    await expect(page.getByTestId('toast-stack')).toBeVisible();
    await expect(page.getByTestId('toast-stack')).toHaveCount(0, { timeout: 7000 });
});

test('language switch updates business page labels', async ({ page }) => {
    await loginAs(page, 'user@example.test');
    await setLanguage(page, 'en');

    await page.goto('/organizations/default-organization/transactions');
    await expect(page.getByTestId('page-header')).toContainText('Transactions');
    await expect(page.getByTestId('organization-transaction-add')).toContainText('Add transaction');
    await expect(page.locator('th').filter({ hasText: 'Actions' }).first()).toBeVisible();

    await page.goto('/organizations/default-organization/accounts');
    await expect(page.getByTestId('page-header')).toContainText('Accounts');
    await expect(page.getByTestId('account-add-action')).toContainText('Add account');

    await page.goto('/organizations/default-organization/reports');
    await expect(page.getByTestId('page-header')).toContainText('All reports');
    await expect(page.getByTestId('reports-hub').getByRole('link', { name: /Account report/ })).toBeVisible();
});

test('document language follows both language switches without a reload', async ({ page }) => {
    await setLanguage(page, 'vi');
    await expect(page.locator('html')).toHaveAttribute('lang', 'vi');

    await setLanguage(page, 'en');
    await expect(page.locator('html')).toHaveAttribute('lang', 'en');

    await setLanguage(page, 'vi');
    await expect(page.locator('html')).toHaveAttribute('lang', 'vi');
});

test('Vietnamese language translates account types and personal navigation', async ({ page }) => {
    await setLanguage(page, 'vi');

    await page.goto('/organizations/default-organization/accounts');
    await expect(page.getByTestId('account-type').first()).toHaveText(/Tiền mặt|Ngân hàng|Tín dụng|Khác/);

    await page.goto('/dashboard');
    await expect(page.getByTestId('nav-link-personal-transactions')).toContainText('Giao dịch');
    await expect(page.getByTestId('nav-link-personal-accounts')).toContainText('Tài khoản');
});

test('login page follows selected Vietnamese language after logout', async ({ page }) => {
    await setLanguage(page, 'vi');

    await page.getByTestId('user-menu').click();
    await page.getByTestId('user-menu-logout').click();
    await page.waitForURL('**/login', { timeout: 15000 });

    await expect(page.getByText('Đăng nhập để quản lý dòng tiền.')).toBeVisible();
    await expect(page.getByLabel('Mật khẩu')).toBeVisible();
    await expect(page.getByText('Ghi nhớ đăng nhập')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Đăng nhập' })).toBeVisible();
});
