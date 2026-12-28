import { expect, test } from '@playwright/test';
import { login, selectAppOption, setLanguage } from './support.js';

test('personal calendar navigation opens the working scoped calendar', async ({ page }) => {
    await page.clock.setFixedTime(new Date('2026-12-04T10:00:00+07:00'));
    await login(page);
    await setLanguage(page, 'vi');
    const nav = page.getByTestId('nav-link-personal-calendar');
    await expect(nav).toHaveAttribute('href', '/personal/finance/calendar');
    await nav.click();
    await expect(page).toHaveURL(/\/personal\/finance\/calendar$/);
    await expect(page.getByTestId('page-header')).toContainText('Lịch và khoản dự kiến');
    await expect(page.getByTestId('personal-dashboard-kpis')).toHaveCount(0);
    const calendar = page.getByTestId('personal-dashboard-calendar');
    await expect(calendar).toBeVisible();
    await expect(page.getByRole('link', { name: /Mở giao dịch cá nhân/i })).toHaveAttribute('href', '/personal/finance/transactions');
    await expect(page.getByTestId('personal-calendar-create-income')).toHaveAttribute('href', '/personal/finance/transactions?create=upcoming_income');
    await expect(page.getByTestId('personal-calendar-create-expense')).toHaveAttribute('href', '/personal/finance/transactions?create=upcoming_expense');
    const event = calendar.locator('.fc-event').first();
    await expect(event).toBeVisible();
    await event.click();
    await expect(page.getByTestId('personal-calendar-detail')).toBeVisible();
    await setLanguage(page, 'en');
    await expect(page.getByTestId('page-header')).toContainText('Calendar / Upcoming');
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(calendar).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(2);
});

test('personal calendar quick actions preselect the correct upcoming type', async ({ page }) => {
    await login(page);
    await setLanguage(page, 'vi');
    for (const [kind, label] of [['income', 'Thu dự kiến'], ['expense', 'Chi dự kiến']]) {
        await page.goto('/personal/finance/calendar');
        await page.getByTestId(`personal-calendar-create-${kind}`).click();
        const form = page.getByTestId('personal-transaction-form-modal');
        await expect(form).toBeVisible();
        await expect(form.getByTestId('personal-transaction-type-select')).toContainText(label);
        await form.getByTestId('modal-cancel-action').click();
        await expect(form).toHaveCount(0);
    }
});

test('personal calendar settles a newly scheduled transaction', async ({ page }) => {
    const name = `E2E calendar page ${Date.now()}`;
    await page.clock.setFixedTime(new Date('2026-12-07T10:00:00+07:00'));
    await login(page);
    await setLanguage(page, 'vi');
    await page.goto('/personal/finance/calendar');
    await page.getByTestId('personal-calendar-create-expense').click();
    const form = page.getByTestId('personal-transaction-form-modal');
    await expect(form.getByTestId('personal-transaction-type-select')).toContainText('Chi dự kiến');
    await selectAppOption(page, 'personal-transaction-account-select', 'E2E Personal Wallet 1783274405765-768');
    await selectAppOption(page, 'personal-transaction-sub-category-select', 'Lunch 1783274405765-768');
    await form.getByTestId('personal-transaction-name').fill(name);
    await form.getByTestId('personal-transaction-amount').fill('1000');
    await expect(form.locator('#personal-transaction-date')).toHaveCount(0);
    await form.locator('#personal-transaction-due-date').fill('2026-12-25');
    const created = page.waitForResponse(response => response.url().endsWith('/personal/finance/transactions') && response.request().method() === 'POST');
    await form.getByTestId('modal-primary-action').click();
    expect((await created).status()).toBeLessThan(400);
    await expect(form).toHaveCount(0);

    await page.goto('/personal/finance/calendar');
    const event = page.getByTestId('personal-dashboard-calendar').locator('.fc-event').filter({ hasText: name });
    await expect(event).toBeVisible();
    await event.click();
    await page.getByTestId('personal-calendar-pay').click();
    const dialog = page.getByTestId('schedule-payment-dialog');
    await dialog.getByTestId('schedule-payment-date').fill('2026-12-05');
    const paid = page.waitForResponse(response => /\/personal\/finance\/transactions\/\d+\/pay$/.test(response.url()) && response.request().method() === 'POST');
    await dialog.getByTestId('modal-primary-action').click();
    expect((await paid).status()).toBeLessThan(400);
    await expect(dialog).toHaveCount(0);
    await expect(page).toHaveURL(/\/personal\/finance\/calendar$/);
    await expect(event).toBeVisible();
    await event.click();
    await expect(page.getByTestId('personal-calendar-pay')).toHaveCount(0);
});
