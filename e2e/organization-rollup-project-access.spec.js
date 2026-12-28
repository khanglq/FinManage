import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

const organization = '/organizations/p01-security-org';

async function readRollup(page) {
    const response = await page.request.get(`${organization}/roll-up-report`);
    expect(response.status()).toBe(200);
    const html = await response.text();
    const pageData = html.match(/<script data-page="app" type="application\/json">(.*?)<\/script>/s);
    expect(pageData).not.toBeNull();
    return JSON.parse(pageData[1]).props.report;
}

test('organization roll-up contains only authorized project finances and updates after revocation', async ({ page, browser, baseURL }) => {
    test.setTimeout(180000);
    await loginAs(page, 'p01-none@example.test');
    await page.goto(`${organization}/roll-up-report`);
    await expect(page.getByTestId('rollup-scope-notice')).toBeVisible();
    const noAccess = await readRollup(page);
    expect(noAccess.totals.transactions_count).toBe(0);
    expect(noAccess.rows).toEqual([]);
    expect((await page.request.get('/projects/p01-b/transactions')).status()).toBe(404);

    await loginAs(page, 'p01-partial@example.test');
    await page.goto('/projects/p01-a');
    await expect(page.getByRole('heading', { name: /giao dịch gần đây|recent transactions/i })).toHaveCount(0);
    const dashboardResponse = await page.request.get('/projects/p01-a');
    expect(dashboardResponse.status()).toBe(200);
    expect(await dashboardResponse.text()).not.toContain('P01 transaction p01-a');
    const projectCsv = await page.request.get('/projects/p01-a/transactions/export');
    expect(projectCsv.status()).toBe(200);
    expect(await projectCsv.text()).toContain('P01 transaction p01-a');
    await page.goto(`${organization}/roll-up-report`);
    await expect(page.getByTestId('rollup-scope-notice')).toBeVisible();
    const partial = await readRollup(page);
    expect(partial.totals.transactions_count).toBe(1);
    expect(partial.totals_by_currency.VND.expense_total).toBe('100.000');
    await expect(page.getByTestId('rollup-summary-VND')).toContainText('100');
    expect(JSON.stringify(partial)).not.toContain('P01 transaction p01-b');
    expect(JSON.stringify(partial)).not.toContain('300.000');

    const csv = await page.request.get(`${organization}/reports/export/categories`);
    expect(csv.status()).toBe(200);
    const csvText = await csv.text();
    expect(csvText).toContain('100.000');
    expect(csvText).not.toContain('300.000');

    const managerContext = await browser.newContext({ baseURL });
    const manager = await managerContext.newPage();
    await loginAs(manager, 'p01-owner@example.test');
    await manager.goto(`${organization}/roll-up-report`);
    await expect(manager.getByTestId('rollup-transaction-row')).toHaveCount(1);
    await expect(manager.getByTestId('rollup-transaction-row')).toContainText('P01 transaction p01-a');
    await expect(manager.getByTestId('rollup-transaction-row')).not.toContainText('P01 transaction p01-b');
    await manager.goto('/projects/p01-a/members');
    const memberRow = manager.getByTestId('project-member-table').locator('tr').filter({ hasText: 'p01-partial@example.test' });
    await expect(memberRow).toBeVisible();
    await memberRow.getByRole('button', { name: /xóa|remove/i }).click();
    const removal = manager.waitForResponse((response) =>
        response.request().method() === 'DELETE'
        && /\/projects\/p01-a\/members\/\d+$/.test(new URL(response.url()).pathname),
    );
    await manager.getByTestId('confirm-dialog-confirm').click();
    expect((await removal).status()).toBe(303);
    await expect(memberRow).toHaveCount(0, { timeout: 30000 });

    const revoked = await readRollup(page);
    expect(revoked.totals.transactions_count).toBe(0);
    expect(revoked.rows).toEqual([]);
    const revokedCsv = await page.request.get(`${organization}/reports/export/categories`);
    expect(revokedCsv.status()).toBe(200);
    expect(await revokedCsv.text()).not.toContain('100.000');
    expect((await page.request.get('/projects/p01-a/transactions/export')).status()).toBe(404);
    await page.reload();
    await expect(page.getByTestId('rollup-category-row')).toHaveCount(0);
    await managerContext.close();
});
