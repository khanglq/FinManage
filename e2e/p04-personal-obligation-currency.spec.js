import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test('personal scope with an open team split requires conversion', async ({ page }) => {
    test.skip(process.env.E2E_DEBT_FIXTURE !== '1' || !/^http:\/\/127\.0\.0\.1:\d+$/.test(process.env.E2E_BASE_URL || ''),
        'Requires isolated pending team obligation fixture.');
    await loginAs(page, 'p04-debt@example.test');
    await page.goto('/personal/finance/settings');
    const advanced = page.getByTestId('scope-timezone');
    await advanced.locator('summary').click();
    await expect(advanced.getByTestId('currency-conversion-required')).toBeVisible();
    await expect(advanced.locator('#scope-currency')).toHaveCount(0);
    await expect(advanced.getByTestId('scope-currency-save')).toHaveCount(0);
});
