import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

test('incorrect login follows English and Vietnamese language selection', async ({ page }) => {
    await loginAs(page, 'admin@example.test');
    for (const [language, expected] of [['en', 'The provided credentials are incorrect.'], ['vi', 'Thông tin đăng nhập không đúng.']]) {
        await setLanguage(page, language);
        await page.getByTestId('user-menu').click();
        await page.getByTestId('user-menu-logout').click();
        await page.waitForURL('**/login');
        await page.locator('#email').fill('missing@example.test');
        await page.locator('#password').fill('incorrect');
        await page.locator('button[type="submit"]').click();
        await expect(page.getByText(expected)).toBeVisible();
        if (language === 'en') await loginAs(page, 'admin@example.test');
    }
});
