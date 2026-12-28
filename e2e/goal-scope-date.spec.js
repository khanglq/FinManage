import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test.use({ timezoneId: 'Pacific/Honolulu' });

test('goal deposit uses scope day even if device clock differs', async ({ page }) => {
    test.setTimeout(120000);
    await loginAs(page, 'p02b-member@example.test');
    await page.clock.setFixedTime(new Date('2040-06-02T00:10:00Z'));
    await page.goto('/personal/finance/goals');
    await expect(page.getByTestId('scope-timezone')).toHaveCount(0);
    expect(await page.evaluate(() => JSON.parse(document.querySelector('script[data-page="app"]').textContent).props.activeScope.businessTimezone)).toBe('America/Los_Angeles');
    const scopeToday = await page.evaluate(() => JSON.parse(document.querySelector('script[data-page="app"]').textContent).props.activeScope.businessToday);
    expect(scopeToday).toMatch(/^\d{4}-\d{2}-\d{2}$/);
    expect(scopeToday.startsWith('2040')).toBe(false);
    const row = page.getByRole('row').filter({ hasText: 'P02B timezone goal' });
    await row.locator('button').first().click();
    await page.locator('#personal-goal-deposit').fill('1');
    const requestPromise = page.waitForRequest(request => request.method() === 'POST' && /\/personal\/finance\/goals\/\d+\/deposit$/.test(new URL(request.url()).pathname));
    await page.getByTestId('modal-primary-action').click();
    const request = await requestPromise;
    expect(request.postDataJSON().recorded_on).toBe(scopeToday);
    await expect(page.getByRole('dialog')).toHaveCount(0);
});
