import { expect, test } from '@playwright/test';
import { login, setLanguage } from './support.js';

test('waived team split history is translated in Vietnamese and English', async ({ page }) => {
    test.setTimeout(120000);
    await login(page);
    await setLanguage(page, 'vi');
    expect((await page.goto('/teams/e2e-split-language-20261207/transactions')).status()).toBe(200);
    const history = page.getByTestId('split-history-2200');
    await history.locator('summary').click();
    await expect(history).toContainText('Miễn phần chia');
    await expect(history).toContainText('Đã miễn');
    await setLanguage(page, 'en');
    if (!await history.evaluate((element) => element.open)) await history.locator('summary').click();
    await expect(history).toContainText('Waived share');
    await expect(history).toContainText('Waived');
    await setLanguage(page, 'vi');
});
