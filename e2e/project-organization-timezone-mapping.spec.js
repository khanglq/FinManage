import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test.use({ timezoneId: 'Pacific/Honolulu' });

test('one project instant maps and filters by the organization local date', async ({ page }) => {
    test.setTimeout(120000);
    await loginAs(page, 'p01-owner@example.test');
    await page.goto('/projects/p02b-project/transactions');
    const projectRow = page.getByRole('row').filter({ hasText: 'P02B boundary instant' });
    await expect(projectRow).toBeVisible();
    await expect(projectRow).toContainText('2026-12-16');

    await page.goto('/organizations/p02b-org/roll-up-report?date_from=2026-12-17&date_to=2026-12-17');
    await expect(page.getByTestId('scope-timezone')).toHaveCount(0);
    expect(await page.evaluate(() => JSON.parse(document.querySelector('script[data-page="app"]').textContent).props.activeScope.businessTimezone)).toBe('Asia/Ho_Chi_Minh');
    await expect(page.getByTestId('rollup-category-row')).toContainText('P02B new mapping');
    await expect(page.getByTestId('rollup-category-row')).not.toContainText('P02B old mapping');
    await expect(page.getByTestId('rollup-transaction-row')).toContainText('P02B boundary instant');
    await expect(page.getByTestId('rollup-transaction-row')).toContainText('2026-12-17');
    await expect(page.getByTestId('rollup-summary-VND')).toContainText('777');

    await page.getByTestId('rollup-date-from').fill('2026-12-16');
    await page.getByTestId('rollup-date-to').fill('2026-12-16');
    await page.getByTestId('rollup-filter-submit').click();
    await expect(page.getByTestId('rollup-category-row')).toHaveCount(0);
});
