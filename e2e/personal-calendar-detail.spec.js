import { expect, test } from '@playwright/test';
import { login, setLanguage } from './support.js';

test('personal calendar opens the selected transaction and settles it through its own account', async ({ page }) => {
    test.setTimeout(120000);
    await page.clock.setFixedTime(new Date('2026-12-07T10:00:00+07:00'));
    await login(page);
    await setLanguage(page, 'vi');
    const name = process.env.E2E_CALENDAR_FIXTURE_NAME || 'E2E CALENDAR 20261207-02';
    const calendar = page.getByTestId('personal-dashboard-calendar');
    const event = calendar.locator('.fc-event').filter({ hasText: name });
    await expect(event).toBeVisible();
    await event.click();
    const detail = page.getByTestId('personal-calendar-detail');
    await expect(detail).toContainText(name);
    await expect(detail).toContainText('E2E Personal Wallet');
    await expect(detail).toContainText('VND');
    await page.getByTestId('personal-calendar-pay').click();
    const dialog = page.getByTestId('schedule-payment-dialog');
    await expect(dialog).toContainText(name);
    await dialog.getByTestId('schedule-payment-date').fill('2026-12-06');
    const response = page.waitForResponse((item) => item.request().method() === 'POST' && /\/personal\/finance\/transactions\/\d+\/pay$/.test(item.url()));
    await dialog.getByTestId('modal-primary-action').click();
    expect([302, 303]).toContain((await response).status());
    await expect(dialog).toHaveCount(0);
    await expect(event).toBeVisible();
    await event.click();
    await expect(page.getByTestId('personal-calendar-pay')).toHaveCount(0);
});
