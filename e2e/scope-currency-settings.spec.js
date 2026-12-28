import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test('personal currency edits and team zero-account settings use the same advanced section', async ({ page }) => {
    const prefix = process.env.E2E_TEAM_CURRENCY_PREFIX;
    test.skip(!prefix || !/^http:\/\/127\.0\.0\.1:\d+$/.test(process.env.E2E_BASE_URL || ''), 'Requires isolated currency fixtures.');
    await loginAs(page, prefix + '@example.test');
    await page.goto('/personal/finance/settings');
    const advanced = page.getByTestId('scope-timezone');
    await expect(advanced).toHaveCount(1);
    await advanced.locator('summary').click();
    const select = advanced.locator('#scope-currency');
    await expect(select).toBeVisible();
    const target = await select.inputValue() === 'USD' ? 'VND' : 'USD';
    await select.selectOption(target);
    const response = page.waitForResponse(r => r.request().method() === 'PATCH' && r.url().endsWith('/currency'));
    await advanced.getByTestId('scope-currency-save').click();
    expect((await response).status()).toBe(303);
    await page.reload();
    await advanced.locator('summary').click();
    await expect(select).toHaveValue(target);

    await page.goto('/teams/' + prefix + '-conflict/settings');
    await advanced.locator('summary').click();
    await expect(advanced.getByTestId('currency-conversion-required')).toBeVisible();
    await expect(select).toHaveCount(0);
    await expect(advanced.getByTestId('scope-currency-save')).toHaveCount(0);
});
