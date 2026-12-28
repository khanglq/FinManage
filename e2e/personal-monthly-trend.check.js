// Run against a dedicated fixture server and a visible Edge started with CDP.
// The caller owns the browser profile, fixture, and output directory.
import assert from 'node:assert/strict';
import { chromium, expect } from '@playwright/test';

const base = process.env.E2E_BASE_URL;
const cdp = process.env.E2E_CDP_URL;
const screenshot = process.env.E2E_SCREENSHOT_PATH;
if (!base || !cdp || !screenshot) throw new Error('E2E_BASE_URL, E2E_CDP_URL and E2E_SCREENSHOT_PATH are required');

const browser = await chromium.connectOverCDP(cdp);
try {
    const context = browser.contexts()[0];
    const page = context.pages()[0] || await context.newPage();
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto(`${base}/login`);
    if (await page.locator('#email').count()) {
        await page.locator('#email').fill('p09a-local@example.test');
        await page.locator('#password').fill('password');
        await page.locator('button[type="submit"]').click();
    }
    await expect(page.getByTestId('app-shell')).toBeVisible({ timeout: 45000 });
    const languageMenu = page.getByTestId('language-menu');
    if (!(await languageMenu.innerText()).includes('VI')) {
        await languageMenu.click();
        await page.getByTestId('language-option-vi').click();
        await expect(languageMenu).toContainText('VI');
    }
    await page.goto(`${base}/personal/finance/reports?date_from=2026-01-01&date_to=2026-02-28`);
    await expect(page.getByTestId('personal-monthly-trend')).toBeVisible();
    await expect(page.getByTestId('cashflow-trend-chart').locator('svg')).toBeVisible();
    const table = page.getByTestId('personal-report-months');
    await expect(table.locator('tbody tr')).toHaveCount(2);
    await expect(table.locator('tbody tr').nth(0)).toContainText('2026-01');
    await expect(table.locator('tbody tr').nth(1)).toContainText('2026-02');
    await expect(table.locator('tbody tr').nth(0)).toContainText('0,40 USD');
    await expect(table.locator('tbody tr').nth(0)).toContainText('1,70 USD');
    await expect(table.locator('tbody tr').nth(0)).toContainText('0,50 USD');
    await expect(table.locator('tbody tr').nth(1)).toContainText('0,30 USD');
    await page.screenshot({ path: screenshot, fullPage: true });

    await page.locator('#personal-report-type').selectOption('expense');
    await page.locator('#personal-report-account').selectOption({ label: 'Vi test P09A' });
    await page.locator('#personal-report-category').selectOption({ label: 'P09A test / Muc test' });
    await page.locator('#personal-report-to').fill('2026-01-31');
    await page.getByRole('button', { name: /Áp dụng bộ lọc|Apply filters/i }).click();
    await expect(table.locator('tbody tr')).toHaveCount(1);
    await expect(table.locator('tbody tr')).toContainText('2026-01');
    const csvUrl = await page.getByRole('link', { name: /Xuất CSV|Export CSV/i }).getAttribute('href');
    const csvResponse = await page.request.get(new URL(csvUrl, base).href);
    assert.equal(csvResponse.status(), 200);
    assert.ok(!(await csvResponse.text()).includes('R01 February expense'));

    await page.locator('#personal-report-from').fill('2030-01-01');
    await page.locator('#personal-report-to').fill('2030-01-31');
    await page.getByRole('button', { name: /Áp dụng bộ lọc|Apply filters/i }).click();
    await expect(page.getByTestId('personal-monthly-trend')).toHaveCount(0);
    await page.locator('#personal-report-from').fill('2026-01-01');
    await page.locator('#personal-report-to').fill('2026-01-31');
    await page.getByRole('button', { name: /Áp dụng bộ lọc|Apply filters/i }).click();
    if (!(await languageMenu.innerText()).includes('EN')) {
        await languageMenu.click();
        await page.getByTestId('language-option-en').click();
    }
    await expect(page.getByTestId('personal-monthly-trend')).toContainText('Actual income and expense trend');
    await page.getByTestId('personal-report-months').getByRole('row').filter({ hasText: '2026-01' })
        .getByRole('link', { name: 'View transactions' }).click();
    await expect(page.getByTestId('report-drilldown-context')).toContainText('2026-01-01 – 2026-01-31');
    await expect(page.getByTestId('report-drilldown-context')).toContainText('including planned transactions');
    await expect(page.getByText('P09A 50', { exact: true })).toBeVisible();
    await expect(page.getByText('P09A 100', { exact: true })).toBeVisible();
    await expect(page.getByText('R01 February expense', { exact: true })).toHaveCount(0);
    await page.getByRole('link', { name: 'View all transactions' }).click();
    await expect(page.getByTestId('report-drilldown-context')).toHaveCount(0);
    await expect(page.getByText('R01 February expense', { exact: true })).toBeVisible();
    assert.deepEqual(errors, []);
    console.log('PASS: visible Edge trend, filters, CSV, English and report drilldown');
} finally {
    await browser.close();
}
