import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test.use({ timezoneId: 'Pacific/Honolulu' });

test('admin audit filtering and display share the configured timezone', async ({ page }) => {
    test.setTimeout(120000);
    await loginAs(page, 'p02b-admin@example.test');
    await page.goto('/admin/audit-log');
    const props = await page.evaluate(() => JSON.parse(document.querySelector('script[data-page="app"]').textContent).props);
    expect(props.app.businessTimezone).toBe('America/Los_Angeles');
    await expect(page.getByText('America/Los_Angeles', { exact: false })).toBeVisible();
    await page.locator('#audit-actor').fill(String(props.auth.user.id));
    await page.locator('#audit-from').fill('2026-12-16');
    await page.locator('#audit-to').fill('2026-12-16');
    await page.getByTestId('admin-audit-filters').locator('button[type="submit"]').click();
    const rows = page.getByTestId('admin-audit-table').locator('tbody tr');
    await expect(rows).toHaveCount(2);
    await expect(rows.nth(0)).toContainText(/16\/12\/(?:20)?26|12\/16\/(?:20)?26/);
    await expect(rows.nth(1)).toContainText(/16\/12\/(?:20)?26|12\/16\/(?:20)?26/);
});
