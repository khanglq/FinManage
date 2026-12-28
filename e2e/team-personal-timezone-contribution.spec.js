import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test.use({ timezoneId: 'Pacific/Honolulu' });

test('one team-recorded contribution displays the appropriate date in both scopes', async ({ page }) => {
    test.setTimeout(120000);
    await loginAs(page, 'p01-owner@example.test');
    await page.goto('/teams/p02b-timezone-team/contributions');
    await expect(page.getByTestId('scope-timezone')).toHaveCount(0);
    expect(await page.evaluate(() => JSON.parse(document.querySelector('script[data-page="app"]').textContent).props.activeScope.businessTimezone)).toBe('Asia/Ho_Chi_Minh');
    const teamRow = page.getByTestId('team-contribution-table').getByRole('row').filter({ hasText: 'p02b-member@example.test' });
    await expect(teamRow).toContainText('2026-12-17');

    await loginAs(page, 'p02b-member@example.test');
    await page.goto('/personal/finance/contributions');
    await expect(page.getByTestId('scope-timezone')).toHaveCount(0);
    expect(await page.evaluate(() => JSON.parse(document.querySelector('script[data-page="app"]').textContent).props.activeScope.businessTimezone)).toBe('America/Los_Angeles');
    const personalRow = page.getByTestId('personal-contribution-table').getByRole('row').filter({ hasText: 'P02B timezone team' });
    await expect(personalRow).toContainText('2026-12-16');
});

test('team settlement displays its local payment date instead of the UTC date', async ({ page }) => {
    test.setTimeout(120000);
    await loginAs(page, 'p01-owner@example.test');
    await page.goto('/teams/p02b-timezone-team/settlements');
    await expect(page.getByTestId('scope-timezone')).toHaveCount(0);
    expect(await page.evaluate(() => JSON.parse(document.querySelector('script[data-page="app"]').textContent).props.activeScope.businessTimezone)).toBe('Asia/Ho_Chi_Minh');
    const payment = page.locator('tr.table-light').filter({ hasText: '#2' });
    await expect(payment).toContainText('2026-12-17');
    await expect(payment).not.toContainText('2026-12-16');
});
