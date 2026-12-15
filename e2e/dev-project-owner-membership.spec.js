import { expect, test } from '@playwright/test';
import { csrfRequest, login, setLanguage } from './support.js';

test('Project owners can read active and paused scopes but cannot write a paused Project', async ({ page }) => {
    await login(page);
    for (const code of ['E2E-1783143216030', 'E2E-1783143571949', 'FACTORY-B']) {
        const response = await page.goto(`/projects/${code}/transactions`);
        expect(response.status(), code).toBe(200);
        await expect(page.getByTestId('app-shell')).toBeVisible();
        if (code === 'E2E-1783143216030') {
            await expect(page.getByTestId('project-transaction-add-action')).toBeVisible();
        }
    }
    const paused = await page.goto('/projects/FACTORY-A/transactions');
    expect(paused.status()).toBe(200);
    const props = await page.evaluate(() => JSON.parse(document.querySelector('script[data-page="app"]').textContent).props);
    expect(props.project.status).toBe('paused');
    await expect(page.getByTestId('project-transaction-add-action')).toHaveCount(0);
    await expect(page.getByTestId('project-transaction-import-action')).toHaveCount(0);
    for (const action of ['pay', 'edit', 'delete']) {
        await expect(page.locator(`[data-testid^="project-transaction-${action}-"]`)).toHaveCount(0);
    }
    await setLanguage(page, 'vi');
    await expect(page.getByTestId('project-transactions-read-only')).toContainText('chỉ có thể xem giao dịch');
    await setLanguage(page, 'en');
    await expect(page.getByTestId('project-transactions-read-only')).toContainText('transactions are read-only');
    expect(props.accounts.length).toBeGreaterThan(0);
    expect(props.project_sub_categories.length).toBeGreaterThan(0);
    const name = `E2E paused write blocked ${Date.now()}`;
    const write = await csrfRequest(page, 'POST', '/projects/FACTORY-A/transactions', {
        form: {
            account_id: String(props.accounts[0].id),
            sub_category_id: String(props.project_sub_categories[0].id),
            type: 'expense', name, amount: '100.000', transaction_date: '2026-07-18',
        },
    });
    expect(write.status()).toBe(404);
    await page.reload();
    await expect(page.getByRole('row').filter({ hasText: name })).toHaveCount(0);
    await page.goto('/projects/FACTORY-A/transactions?create=expense');
    await expect(page.getByTestId('project-transaction-form-modal')).toHaveCount(0);
});
