import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

test('Organization calendar opens a scoped transaction with its currency', async ({ page }) => {
    await loginAs(page, 'user@example.test');
    await setLanguage(page, 'vi');
    const base = '/organizations/default-organization/calendar';
    for (const oldPath of ['/calendar', '/calendar/events', '/calendar/index']) {
        expect((await page.request.get(oldPath, { maxRedirects: 0 })).status()).toBe(404);
    }
    const response = await page.request.get(`${base}/events`);
    expect(response.status()).toBe(200);
    const events = await response.json();
    expect(events.length).toBeGreaterThan(0);
    const event = events[0];
    await page.clock.setFixedTime(new Date(`${event.start}T12:00:00+07:00`));
    expect((await page.goto(base)).status()).toBe(200);
    const item = page.locator('.fc-event').filter({ hasText: event.title }).first();
    await expect(item).toBeVisible();
    await item.click();
    await expect(page.locator('main')).toContainText(event.title);
    await expect(page.locator('main')).toContainText(event.currency);
    await expect(page.locator(`a[href="${base}"]`).first()).toBeVisible();
    await setLanguage(page, 'en');
    await expect(page.locator('main')).toContainText('Details');
});
