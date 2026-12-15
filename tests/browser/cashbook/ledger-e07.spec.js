import {test, expect} from '@playwright/test';
import {execFileSync} from 'node:child_process';
import {loginAs, selectAppOption} from '../../../e2e/support.js';

const fixture = (...args) => JSON.parse(execFileSync(process.env.E2E_PHP_BINARY, ['tests/browser/cashbook/fixture.php', ...args.map(String)], {encoding: 'utf8'}));
const receipt = {
    name: 'e07-receipt.png', mimeType: 'image/png',
    buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l1sAAAAASUVORK5CYII=', 'base64'),
};
for (const kind of ['personal', 'organization', 'team']) {
    test('E07 four balances, receipt and void history in ' + kind, async ({page, request}) => {
        expect((await (await request.get('/__w03_test_environment')).json()).db).toBe(process.env.DB_DATABASE);
        const f = fixture('ledger-seed', kind);
        const name = f.tag + ' expense';
        const balances = [];
        let transactionId;
        function checkBalance(balance, amount, voided = false) {
            const result = fixture('ledger-state', f.account);
            expect(Number(result.scope)).toBe(f.scope);
            expect(result.balance).toBe(balance);
            expect(result.rows).toHaveLength(amount ? 1 : 0);
            if (amount) {
                const tx = result.rows[0];
                transactionId ??= tx.id;
                expect(tx.id).toBe(transactionId);
                expect(Number(tx.finance_scope_id)).toBe(f.scope);
                expect(Number(tx.account_id)).toBe(f.account);
                expect(tx.project_id).toBeNull();
                expect(tx.amount).toBe(amount);
                expect(tx.currency_snapshot).toBe('VND');
                expect(tx.status).toBe('settled');
                expect(tx.receipt_original_name).toBe(receipt.name);
                expect(Boolean(tx.deleted_at)).toBe(voided);
            }
            balances.push(balance);
        }
        async function readReceipt(row) {
            const link = row.locator('a[href$="/receipt"]');
            await expect(link).toBeVisible();
            const response = await page.request.get(await link.getAttribute('href'));
            expect(response.status()).toBe(200);
            expect(response.headers()['content-type']).toContain('image/png');
            expect((await response.body()).equals(receipt.buffer)).toBeTruthy();
        }
        await loginAs(page, f.email);
        await page.goto(f.path + '?search=' + encodeURIComponent(name));
        const prefix = kind === 'organization' ? 'transaction' : kind + '-transaction';
        const form = page.getByTestId(prefix + '-form-modal');
        const add = kind === 'organization' ? 'transaction-add-action' : prefix + '-add';
        const row = page.getByRole('row').filter({hasText: name});
        const save = form.getByTestId('modal-primary-action');
        checkBalance('1000000.000');
        await page.getByTestId(add).click();
        if (kind === 'organization') await selectAppOption(page, 'transaction-type-select', /^Chi$|^Expense$/i);
        await selectAppOption(page, prefix + '-account-select', f.accountName);
        await selectAppOption(page, prefix + '-sub-category-select', f.leafName);
        await form.locator('#' + prefix + '-name').fill(name);
        const amount = form.locator('#' + prefix + '-amount');
        await amount.fill('');
        await save.click();
        await expect(form.locator('.invalid-feedback:visible').first()).toBeVisible();
        await expect(page).toHaveURL(url => url.pathname === f.path);
        await expect(form.locator('#' + prefix + '-name')).toHaveValue(name);
        await expect(page.getByTestId(prefix + '-account-select')).toContainText(f.accountName);
        await amount.fill('100000');
        await expect(form.locator('input[type=file]')).toHaveCount(1);
        await form.locator('input[type=file]').setInputFiles(receipt);
        await save.click();
        await expect(form).toHaveCount(0, {timeout: 20000});
        await page.reload();
        await readReceipt(row);
        checkBalance('900000.000', '100000.000');
        await row.locator('button.btn-outline-primary').click();
        await expect(amount).toHaveValue(/100000/);
        await amount.fill('120000');
        await save.click();
        await expect(form).toHaveCount(0, {timeout: 20000});
        await page.reload();
        await readReceipt(row);
        checkBalance('880000.000', '120000.000');
        await row.locator('button.btn-outline-danger').click();
        await page.getByTestId('confirm-dialog-confirm').click();
        await expect(page.getByTestId('confirm-dialog')).toHaveCount(0);
        await expect.poll(() => fixture('ledger-state', f.account).balance).toBe('1000000.000');
        if (kind === 'organization') await page.goto('/accounts/' + f.account + '?search=' + encodeURIComponent(name));
        else await page.reload();
        await expect(row).toContainText(/Đã hủy|Voided/i);
        await readReceipt(row);
        await expect(row.locator('button.btn-outline-danger')).toHaveCount(0);
        checkBalance('1000000.000', '120000.000', true);
        if (kind === 'team') {
            const own = await row.locator('a[href$="/receipt"]').getAttribute('href');
            const other = '/teams/' + f.otherTeamCode + '/transactions/' + transactionId + '/receipt';
            expect((await page.request.get(other, {maxRedirects: 0})).status()).toBe(404);
            expect((await request.get(own, {maxRedirects: 0})).status()).toBe(302);
        }
        console.log(JSON.stringify({ledger: kind, owner: f.scope, account: f.account, transaction: transactionId, balances, receipt: receipt.name}));
    });
}
