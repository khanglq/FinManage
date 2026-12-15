import { expect, test } from '@playwright/test';
import { csrfRequest, login, selectAppOption, setLanguage } from './support.js';

test('Organization goals remain scoped and become read-only when archived', async ({ page }) => {
    test.setTimeout(150000);
    const organization = '/organizations/E2E-LIFECYCLE-20261207';
    const goals = `${organization}/goals`;
    const name = `Scoped goal E2E ${Date.now()}`;
    let archived = false;

    await login(page);
    await setLanguage(page, 'vi');
    try {
        expect((await page.goto(goals)).status()).toBe(200);
        await page.getByTestId('goal-add-action').click();
        const form = page.getByTestId('goal-form-modal');
        await form.locator('#goal-name').fill(name);
        await form.locator('#goal-target').fill('10000');
        const created = page.waitForResponse(r => r.url().endsWith(goals) && r.request().method() === 'POST');
        await form.getByTestId('modal-primary-action').click();
        expect((await created).status()).toBeLessThan(400);
        await expect(form).toHaveCount(0);
        const row = page.locator('.compact-list-item').filter({ hasText: name });
        await expect(row).toHaveCount(1);
        await row.getByRole('button', { name: /Nạp tiền|Deposit/i }).click();
        const modal = page.getByTestId('goal-deposit-modal');
        await modal.locator('#goal-deposit-amount').fill('2000');
        const deposited = page.waitForResponse(r => /\/goals\/\d+\/deposit$/.test(r.url()) && r.request().method() === 'POST');
        await modal.getByTestId('modal-primary-action').click();
        expect((await deposited).status()).toBeLessThan(400);
        await expect(row).toContainText('20%');

        await page.goto(`${organization}/settings`);
        await page.getByTestId('organization-settings-toggle').click();
        await page.getByTestId('confirm-dialog-confirm').click();
        await expect(page.getByTestId('organization-settings-toggle')).toContainText('Khôi phục');
        archived = true;
        expect((await page.goto(goals)).status()).toBe(200);
        await expect(page.locator('.compact-list-item').filter({ hasText: name })).toContainText('20%');
        await expect(page.getByTestId('goal-add-action')).toHaveCount(0);
        expect((await csrfRequest(page, 'POST', goals, { data: { name: 'Blocked', opening_amount: '0', target_amount: '100' } })).status()).toBe(404);
    } finally {
        if (archived) {
            await page.goto(`${organization}/settings`);
            await page.getByTestId('organization-settings-toggle').click();
            await page.getByTestId('confirm-dialog-confirm').click();
            await expect(page.getByTestId('organization-settings-toggle')).toContainText('Lưu trữ');
        }
    }
});

test('editing a goal keeps its inactive account visible without allowing new assignment', async ({ page }) => {
    test.setTimeout(120000);
    const organization = '/organizations/E2E-LIFECYCLE-20261207';
    const goals = `${organization}/goals`;
    const name = `Inactive account goal ${Date.now()}`;
    const accountName = `Goal account ${Date.now()}`;
    await login(page);
    await setLanguage(page, 'vi');
    await page.goto(`${organization}/accounts`);
    const accountData = { name: accountName, opening_balance: '0', currency: 'VND', type: 'cash', is_active: '1' };
    expect((await csrfRequest(page, 'POST', `${organization}/accounts`, { form: accountData })).status()).toBe(302);
    await page.goto(goals);
    await page.getByTestId('goal-add-action').click();
    let form = page.getByTestId('goal-form-modal');
    await form.locator('#goal-name').fill(name);
    await form.locator('#goal-target').fill('1000');
    await selectAppOption(page, 'goal-account-select', accountName);
    const saved = page.waitForResponse(r => r.url().endsWith(goals) && r.request().method() === 'POST');
    await form.getByTestId('modal-primary-action').click();
    expect((await saved).status()).toBeLessThan(400);
    await expect(form).toHaveCount(0);
    await page.goto(`${organization}/accounts`);
    await page.locator('tr').filter({ hasText: accountName }).getByRole('button', { name: /Sửa|Edit/i }).click();
    const accountForm = page.getByTestId('account-form-modal');
    await accountForm.locator('input[type="checkbox"]').uncheck();
    const updated = page.waitForResponse(r => /\/accounts\/\d+$/.test(r.url()) && r.request().method() === 'PUT');
    await accountForm.getByTestId('modal-primary-action').click();
    expect((await updated).status()).toBeLessThan(400);
    await page.goto(goals);
    const row = page.locator('.compact-list-item').filter({ hasText: name });
    await row.getByRole('button', { name: /Sửa|Edit/i }).click();
    form = page.getByTestId('goal-form-modal');
    await expect(form.getByTestId('goal-account-select')).toContainText(`${accountName} (Không còn khả dụng)`);
    await form.getByTestId('modal-cancel-action').click();
    await page.getByTestId('goal-add-action').click();
    form = page.getByTestId('goal-form-modal');
    await form.getByTestId('goal-account-select').click();
    await expect(page.locator('.multiselect-dropdown:not(.is-hidden) .multiselect-option').filter({ hasText: accountName })).toHaveCount(0);
});
