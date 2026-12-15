import { expect, test } from '@playwright/test';
import { login, setLanguage } from './support.js';

test('personal calendar opens existing transaction details on dev without changing data', async ({ page }) => {
    await page.clock.setFixedTime(new Date('2026-12-04T10:00:00+07:00'));
    await login(page);
    await setLanguage(page, 'vi');
    const event = page.getByTestId('personal-dashboard-calendar').locator('.fc-event').filter({ hasText: 'test giao dịch abcde' });
    await expect(event).toBeVisible();
    await event.click();
    await expect(page.getByTestId('personal-calendar-detail')).toContainText('test giao dịch abcde');
});
