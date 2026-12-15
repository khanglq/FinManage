import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

test('Organization owner can open scoped budgets and goals on dev', async ({ page }) => {
    test.setTimeout(120000);
    await loginAs(page, 'user@example.test');
    await setLanguage(page, 'vi');
    expect((await page.goto('/goals')).status()).toBe(404);
    expect((await page.goto('/budgets')).status()).toBe(404);
    const base = '/organizations/default-organization';
    for (const [path, name] of [['budgets', 'Ngân sách'], ['goals', 'Mục tiêu']]) {
        expect((await page.goto(`${base}/${path}`)).status()).toBe(200);
        await expect(page.getByTestId('app-shell')).toBeVisible();
        await expect(page.getByRole('complementary', { name: 'Điều hướng chính' }).getByRole('link', { name, exact: true })).toBeVisible();
    }
});
