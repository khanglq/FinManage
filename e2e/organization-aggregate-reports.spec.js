import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

test('Organization aggregate reports retain the selected scope when filtering and exporting', async ({ page }) => {
    await loginAs(page, 'user@example.test');
    await setLanguage(page, 'vi');
    const base = '/organizations/default-organization/reports';
    expect((await page.goto(`${base}/monthly?year=2001`)).status()).toBe(200);
    const csv = page.getByTestId('export-csv');
    await expect(csv).toHaveAttribute('href', new RegExp(`${base}/export/monthly\\?year=2001`));
    expect((await page.request.get(await csv.getAttribute('href'))).status()).toBe(200);
    await page.locator('#monthly-year').fill('2002');
    await page.getByRole('button', { name: 'Xem', exact: true }).click();
    await expect(page).toHaveURL(new RegExp(`${base}/monthly\\?.*year=2002`));
    await expect(csv).toHaveAttribute('href', /year=2002/);
    await page.goto(`${base}/income-vs-expense?year=2001`);
    await expect(page.getByTestId('export-csv')).toHaveAttribute('href', new RegExp(`${base}/export/income-vs-expense\\?year=2001`));
    expect((await page.request.get(await page.getByTestId('export-csv').getAttribute('href'))).status()).toBe(200);
    await setLanguage(page, 'en');
    await expect(page.locator('main')).toContainText('Income');
});
