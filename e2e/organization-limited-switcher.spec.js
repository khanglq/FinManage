import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

for (const kind of ['account', 'category']) {
    test(`Organization ${kind}-only member can switch to an authorized page`, async ({ page }) => {
        const endpoint = kind === 'account' ? 'accounts' : 'categories';
        await loginAs(page, `switcher-${kind}-20261205@example.test`);
        await setLanguage(page, 'vi');
        await page.getByTestId('scope-switcher-trigger').click();
        const item = page.getByTestId(`scope-switcher-organization-${kind === 'account' ? 84 : 85}`);
        await expect(item).toBeVisible();
        await expect(item).toContainText('Đang hoạt động');
        await expect(item).toHaveAttribute('href', `/organizations/switcher-${kind}-20261205/${endpoint}`);
        await item.click();
        await expect(page).toHaveURL(new RegExp(`/organizations/switcher-${kind}-20261205/${endpoint}$`));
        await expect(page.getByTestId('app-shell')).toBeVisible();
        const navigation = page.getByRole('complementary', { name: /Điều hướng chính|Main navigation/ }).getByRole('navigation');
        await expect(navigation.locator(`a[href="/organizations/switcher-${kind}-20261205/${endpoint}"]`)).toBeVisible();
        const otherEndpoint = kind === 'account' ? 'categories' : 'accounts';
        await expect(navigation.locator(`a[href="/organizations/switcher-${kind}-20261205/${otherEndpoint}"]`)).toHaveCount(0);
        await page.getByTestId('scope-switcher-trigger').click();
        await expect(item).toContainText('Đang hoạt động');
        await page.getByTestId('scope-switcher-trigger').click();
        await setLanguage(page, 'en');
        await page.getByTestId('scope-switcher-trigger').click();
        await expect(item).toContainText('Active');
    });
}
