import { expect, test } from '@playwright/test';
import { login, loginAs } from './support.js';

test('read-only members can still enter their archived Organization', async ({ page }) => {
    test.setTimeout(180000);
    const base = '/organizations/E2E-LIFECYCLE-20261207';
    let archived = false;
    await login(page);
    try {
        await page.goto(`${base}/settings`);
        await page.getByTestId('organization-settings-toggle').click();
        await page.getByTestId('confirm-dialog-confirm').click();
        await expect(page.getByTestId('organization-settings-toggle')).toContainText(/Khôi phục|Restore/i);
        archived = true;
        for (const kind of ['transactions', 'accounts', 'categories', 'budgets', 'goals']) {
            const email = kind === 'budgets' ? 'e2e-budget-only-20261207@example.test'
                : kind === 'goals' ? 'e2e-goal-only-20261207@example.test'
                    : `e2e-archived-${kind}-20261207@example.test`;
            await loginAs(page, email);
            await page.getByTestId('scope-switcher-trigger').click();
            const entry = page.getByTestId('scope-switcher-organization-130');
            await expect(entry).toHaveAttribute('href', `${base}/${kind}`);
            await entry.click();
            await expect(page).toHaveURL(new RegExp(`${base}/${kind}$`));
            await expect(page.getByTestId('app-shell')).toBeVisible();
            const addAction = { transactions: 'organization-transaction-add', accounts: 'account-add-action', categories: 'category-add-action', budgets: 'budget-add-action', goals: 'goal-add-action' }[kind];
            await expect(page.getByTestId(addAction)).toHaveCount(0);
        }
    } finally {
        if (archived) {
            await login(page);
            await page.goto(`${base}/settings`);
            await page.getByTestId('organization-settings-toggle').click();
            await page.getByTestId('confirm-dialog-confirm').click();
            await expect(page.getByTestId('organization-settings-toggle')).toContainText(/Lưu trữ|Archive/i);
        }
    }
});
