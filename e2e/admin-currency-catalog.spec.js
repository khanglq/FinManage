import { expect, test } from '@playwright/test';
import { login } from './support.js';

test('admin changes currency flags and default together and detects a stale settings form', async ({ page }) => {
    test.skip(process.env.E2E_CURRENCY_ADMIN !== '1' || !/^http:\/\/127\.0\.0\.1:\d+$/.test(process.env.E2E_BASE_URL || ''),
        'Requires isolated settings fixture with both currencies enabled and VND as default.');
    await login(page);
    const open = async (tab) => {
        await tab.goto('/admin/settings');
        const section = tab.getByTestId('admin-currency');
        await section.locator('summary').click();
        return section;
    };
    const section = await open(page);
    const select = section.locator('#settings-currency');
    const vnd = section.getByTestId('currency-VND');
    const save = async (tab) => {
        const done = tab.waitForResponse(r => r.url().endsWith('/settings/application') && r.request().method() === 'POST');
        await tab.locator('form:has(#settings-currency) button.btn-primary').click();
        expect((await done).status()).toBe(303);
        await expect(tab.locator('form:has(#settings-currency) button.btn-primary')).toBeEnabled();
    };
    await expect(select).toHaveValue('VND');
    await expect(section.getByTestId('currency-USD')).toBeChecked();
    await vnd.uncheck();
    await save(page);
    await expect(section.getByText(/đang bật làm mặc định|enabled default currency/)).toBeVisible();
    await select.selectOption('USD');
    const stale = await page.context().newPage();
    await open(stale);
    await save(page);
    await save(stale);
    await expect(stale.getByRole('alert').filter({ hasText: /đã thay đổi|have changed/ })).toBeVisible();
    await stale.close();
    await open(page);
    await expect(select).toHaveValue('USD');
    await expect(vnd).not.toBeChecked();
    await expect(select.locator('option[value="VND"]')).toBeDisabled();
    const status = await page.evaluate(async () => {
        const headers = { 'Content-Type': 'application/json', Accept: 'application/json',
            'X-XSRF-TOKEN': decodeURIComponent(document.cookie.split('; ').find(c => c.startsWith('XSRF-TOKEN=')).split('=')[1]) };
        const props = JSON.parse(document.querySelector('script[data-page="app"]').textContent).props;
        const response = await fetch('/settings/application', { method: 'PATCH', headers,
            body: JSON.stringify({ ...props.application, logo: null, currency: 'EUR', catalog_version: props.catalogVersion }) });
        return [response.status, Boolean((await response.json()).errors?.currency)];
    });
    expect(status).toEqual([422, true]);
    await vnd.check();
    await select.selectOption('VND');
    await save(page);
    await open(page);
    await expect(select).toHaveValue('VND');
    await expect(vnd).toBeChecked();
});
