import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test('finish verification of the existing contribution and settlement runs', async ({ page }) => {
    test.setTimeout(120000);
    const contributionTeam = 'E2E Contribution Team 1796518570229-51';
    const rejection = 'Rejected contribution 1796518570229-51';
    await loginAs(page, 'user@example.test');
    await page.goto('/personal/finance/transactions?search=' + encodeURIComponent(contributionTeam));
    await expect(page.getByTestId('personal-transaction-table').getByRole('row').filter({ hasText: contributionTeam })).toHaveCount(2);
    await page.goto('/personal/finance/contributions');
    let rows = page.getByTestId('personal-contribution-table').getByRole('row').filter({ hasText: contributionTeam });
    if (await rows.count() !== 3) {
        const next = page.getByRole('navigation', { name: /Phân trang|Pagination/i }).getByRole('link', { name: /Sau|Next/i });
        await next.click();
        rows = page.getByTestId('personal-contribution-table').getByRole('row').filter({ hasText: contributionTeam });
    }
    await expect(rows).toHaveCount(3);
    await expect(rows.filter({ hasText: rejection })).toContainText(/Từ chối|Rejected/i);
    await loginAs(page, 'admin@example.test');
    await page.goto('/teams/settle-1796518859808-268/reports');
    const debt = page.getByTestId('team-report-debt');
    await expect(debt.locator('.metric-card').nth(0)).toContainText(/100[.,]000/);
    await expect(debt.locator('.metric-card').nth(1)).toContainText(/100[.,]000/);
    await expect(debt.locator('.metric-card').nth(2)).toContainText(/0[.,]000/);
    await expect(page.getByTestId('team-report-transactions')).toContainText('Team Event 1796518850300-744');
});
