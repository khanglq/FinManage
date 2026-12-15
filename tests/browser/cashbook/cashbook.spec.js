import {expect, test} from '@playwright/test';
import {execFileSync} from 'node:child_process';
import {loginAs, selectAppOption} from '../../../e2e/support.js';

const fixture = (...args) => JSON.parse(execFileSync(process.env.E2E_PHP_BINARY, ['tests/browser/cashbook/fixture.php', ...args.map(String)], {encoding: 'utf8'}));
let f, path;
test.beforeEach(async ({page, request}, testInfo) => {
    expect((await (await request.get('/__w03_test_environment')).json()).db).toBe(process.env.DB_DATABASE);
    f = fixture('seed', testInfo.title.startsWith('Project records') ? 'receipt' : 'basic');
    path = '/projects/' + f.project + '/transactions';
    await loginAs(page, 'project.manager@example.test');
    await page.goto(path + '?search=' + f.tag);
});
const state = account => fixture('state', account);
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l1sAAAAASUVORK5CYII=', 'base64');
const file = n => ({name: n + '.png', mimeType: 'image/png', buffer: Buffer.concat([png, Buffer.from(n)])});

test('Project records, replaces the receipt and voids with the balance restored', async ({page}) => {
    const name = f.tag + ' expense';
    const modal = page.getByTestId('project-transaction-form-modal');
    const row = page.getByRole('row').filter({hasText: name});
    const amount = modal.locator('#project-transaction-amount');
    const submit = modal.getByTestId('modal-primary-action');
    expect(state(f.cash).balance).toBe('1000000.000');
    await page.getByTestId('project-transaction-add-action').click();
    await selectAppOption(page, 'project-transaction-account-select', f.tag + ' cash');
    await selectAppOption(page, 'project-transaction-project-category-select', 'Construction / Materials');
    await modal.locator('#project-transaction-name').fill(name);
    await amount.fill('');
    await submit.click();
    await expect(modal.locator('.invalid-feedback:visible').first()).toBeVisible();
    await expect(modal.locator('#project-transaction-name')).toHaveValue(name);
    await expect(page.getByTestId('project-transaction-account-select')).toContainText(f.tag);
    await expect(page).toHaveURL(url => url.pathname === path);
    await amount.fill('100000');
    await modal.getByTestId('project-transaction-receipt-upload').setInputFiles(file('first'));
    await submit.click();
    await expect(modal).toHaveCount(0);
    async function verifyReceipt(expected) {
        const href = await row.locator('a[href$="/receipt"]').getAttribute('href');
        const response = await page.request.get(href);
        expect(response.status()).toBe(200);
        expect(response.headers()['content-disposition']).toContain(expected.name);
        expect((await response.body()).equals(expected.buffer)).toBeTruthy();
    }
    async function checkPresentation(status, expense) {
        await expect(row).toContainText(status);
        await expect(page.getByTestId('project-transaction-summary-VND').locator('.metric-value').nth(1)).toHaveText(expense);
        await row.getByRole('button', {name, exact: true}).click();
        const detail = page.getByTestId('project-transaction-detail');
        await expect(detail).toContainText(status);
        await expect(detail).toContainText(f.tag + ' cash');
        await detail.getByTestId('project-transaction-close-detail').click();
    }
    await page.reload();
    await page.getByTestId('project-transaction-reset').click();
    await page.waitForURL(url => url.pathname === path && url.search === '');
    await page.locator('#project-transaction-search').fill(name);
    await page.getByTestId('project-transaction-filter').click();
    await page.waitForURL(url => url.searchParams.get('search') === name);
    await expect(page.locator('tbody tr')).toHaveCount(1);
    await checkPresentation(/Đã ghi sổ|Settled/i, /^100\.000(?:,0+)? VND$/);
    await verifyReceipt(file('first'));
    expect(state(f.cash).balance).toBe('900000.000');
    await row.locator('[data-testid^="project-transaction-edit-"]').click();
    await expect(modal.locator('#project-transaction-name')).toHaveValue(name);
    await expect(page.getByTestId('project-transaction-project-category-select')).toContainText('Materials');
    const chooser = page.getByTestId('project-transaction-project-category-select');
    await chooser.click();
    await chooser.locator('input.multiselect-search').fill(f.tag + ' line');
    const last = chooser.getByRole('option').filter({hasText: f.lastLabel});
    await last.scrollIntoViewIfNeeded();
    await last.click();
    await amount.fill('120000');
    await modal.getByTestId('project-transaction-receipt-upload').setInputFiles(file('replacement'));
    await submit.click();
    await expect(modal).toHaveCount(0);
    await page.reload();
    await checkPresentation(/Đã ghi sổ|Settled/i, /^120\.000(?:,0+)? VND$/);
    await verifyReceipt(file('replacement'));
    expect(state(f.cash).balance).toBe('880000.000');
    await row.locator('[data-testid^="project-transaction-delete-"]').click();
    await page.getByTestId('confirm-dialog-confirm').click();
    await expect(row).toContainText(/Đã hủy|Voided/i);
    await page.reload();
    await expect(row.locator('[data-testid^="project-transaction-edit-"]')).toHaveCount(0);
    await verifyReceipt(file('replacement'));
    await checkPresentation(/Đã hủy|Voided/i, /^0(?:,0+)? VND$/);
    const final = state(f.cash);
    expect(final.balance).toBe('1000000.000');
    expect(final.rows).toHaveLength(1);
    expect(final.rows[0].deleted_at).toBeTruthy();
    expect(Number(final.rows[0].project_sub_category_id)).toBe(f.lastLeaf);
    await expect(row.getByTestId('project-transaction-project-category-cell')).toContainText(f.lastLabel);
    expect(fixture('other', f.otherId)).toEqual(['731.000', null, null]);
    const otherReceipt = await page.request.get('/projects/' + f.otherProject + '/transactions/' + final.rows[0].id + '/receipt');
    expect([403, 404]).toContain(otherReceipt.status());
});

test('Two Project tabs receive success for the same payment; USD is rejected', async ({page, context}) => {
    const tab = await context.newPage();
    await tab.goto(page.url());
    const open = p => p.getByTestId('project-transaction-pay-' + f.bill).click();
    await Promise.all([open(page), open(tab)]);
    const dialog = p => p.getByTestId('schedule-payment-dialog');
    const submit = p => dialog(p).getByTestId('modal-primary-action').click();
    await selectAppOption(page, 'schedule-payment-account', f.tag + ' USD');
    await submit(page);
    await expect(dialog(page).locator('.invalid-feedback')).toBeVisible();
    expect(state(f.payment).balance).toBe('1000000.000');
    await selectAppOption(page, 'schedule-payment-account', f.tag + ' payment');
    async function settle(p) {
        const response = p.waitForResponse(r => r.url().endsWith('/' + f.bill + '/pay') && r.request().method() === 'POST');
        const redirected = p.waitForResponse(r => r.request().method() === 'GET' && r.url().includes(path) && r.headers()['x-inertia'] === 'true');
        await submit(p);
        expect([302, 303]).toContain((await response).status());
        const result = await (await redirected).json();
        expect(result.props.errors).toEqual({});
    }
    await Promise.all([settle(page), settle(tab)]);
    for (const p of [page, tab]) {
        await expect(dialog(p)).toHaveCount(0);
        await p.reload();
        await expect(p.getByTestId('project-transaction-row-' + f.bill)).toContainText(/Đã ghi sổ|Settled/i);
        await expect(p.getByTestId('project-transaction-pay-' + f.bill)).toHaveCount(0);
    }
    const result = state(f.payment);
    expect(result.balance).toBe('700000.000');
    expect(result.rows).toHaveLength(1);
    expect(Number(result.rows[0].schedule_paid_account_id)).toBe(f.payment);
    expect(result.rows[0].amount).toBe('300000.000');
});

test('First USD entry races a change to VND from a second Project tab', async ({page, context}) => {
    const tab = await context.newPage();
    await tab.goto('/projects/' + f.project + '/accounts');
    const send = (p, url, method, data) => p.evaluate(async ({url, method, data}) => {
        const token = decodeURIComponent(document.cookie.split('; ').find(c => c.startsWith('XSRF-TOKEN=')).slice(11));
        const response = await fetch(url, {method, headers: {'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': token}, body: JSON.stringify(data)});
        return {status: response.status, errors: response.status === 422 ? (await response.json()).errors : {}};
    }, {url, method, data});
    const [entry, change] = await Promise.all([
        send(page, path, 'POST', {name: f.tag + ' first', amount: '0.25', account_id: f.usd, expected_account_currency: 'USD', project_sub_category_id: f.leaf, type: 'expense', transaction_date: '2026-12-01'}),
        send(tab, '/projects/' + f.project + '/accounts/' + f.usd, 'PUT', {name: f.tag + ' USD', opening_balance: '0', currency: 'VND'}),
    ]);
    const result = state(f.usd);
    if (result.currency === 'USD') {
        expect([entry.status, change.status]).toEqual([200, 422]);
        expect(change.errors).toHaveProperty('currency');
        expect(result.rows).toHaveLength(1);
        expect(result.rows[0].currency_snapshot).toBe('USD');
        expect(result.balance).toBe('-0.250');
    } else {
        expect(result.currency).toBe('VND');
        expect([entry.status, change.status]).toEqual([422, 200]);
        expect(Object.keys(entry.errors)).toEqual(expect.arrayContaining([expect.stringMatching(/^(amount|account_id)$/)]));
        expect(result.rows).toHaveLength(0);
        expect(result.balance).toBe('0.000');
    }
    await page.reload();
    await expect(page.getByRole('row').filter({hasText: f.tag + ' first'})).toHaveCount(result.rows.length);
});
