import { expect, test } from '@playwright/test';
import { login } from './support.js';

test.beforeEach(async ({ page }) => {
    await login(page);
});

test('personal dashboard exposes its overview and workspace sections', async ({ page }) => {
    await expect(page.getByTestId('page-header')).toBeVisible();
    await expect(page).toHaveURL(/\/personal\/finance$/);
    await expect(page.getByTestId('personal-dashboard-kpis').first()).toBeVisible();
    await expect(page.getByTestId('personal-dashboard-kpis').first().locator('.col-md-3')).toHaveCount(4);
    await expect(page.getByTestId('personal-dashboard-recent')).toBeVisible();
    await expect(page.getByTestId('personal-dashboard-calendar')).toBeVisible();
    for (const path of ['transactions', 'accounts', 'categories', 'budgets', 'goals']) {
        await expect(page.locator(`main a[href="/personal/finance/${path}"]`).first()).toBeVisible();
    }
});

test('personal dashboard calendar shows a complete navigable month grid', async ({ page }) => {
    const calendar = page.getByTestId('personal-dashboard-calendar');

    await expect(calendar.locator('.fc')).toBeVisible();
    await expect(calendar.locator('.fc-daygrid')).toBeVisible();
    await expect(calendar.locator('.fc-daygrid-day')).toHaveCount(42);
    await expect(calendar.locator('.compact-list')).toHaveCount(0);
    const title = calendar.locator('.fc-toolbar-title');
    const initial = await title.innerText();
    await calendar.locator('.fc-next-button').click();
    await expect(title).not.toHaveText(initial);
    await calendar.locator('.fc-prev-button').click();
    await expect(title).toHaveText(initial);
});

test('personal calendar occupies a separate full-width row below recent transactions', async ({ page }) => {
    const calendarRow = page.getByTestId('personal-dashboard-calendar-row');
    const recent = page.getByTestId('personal-dashboard-recent');
    await expect(calendarRow.locator('.col-12')).toHaveCount(1);
    await expect(calendarRow.getByTestId('personal-dashboard-recent')).toHaveCount(0);
    const recentBox = await recent.boundingBox();
    const calendarBox = await calendarRow.boundingBox();
    expect(calendarBox.y).toBeGreaterThanOrEqual(recentBox.y + recentBox.height - 1);
});
