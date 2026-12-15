import {expect, test} from '@playwright/test';
import {execFileSync} from 'node:child_process';
import {csrfRequest, loginAs} from '../../../e2e/support.js';

for (const scope of ['global','project']) {
    test(scope + ' historical budget, report and active assignments', async ({page}) => {
        const environment = await page.request.get('/__w03_test_environment');
        expect(environment.ok()).toBeTruthy();
        expect((await environment.json()).db).toBe(process.env.DB_DATABASE);
        const project = scope === 'project';
        const f = JSON.parse(execFileSync(process.env.E2E_PHP_BINARY, ['tests/browser/history-reports/fixture.php',scope]));
        await loginAs(page,f.email);
        const prefix = project ? '/projects/'+f.project : '';
        const budgets = prefix+'/budgets';
        expect((await page.goto(budgets)).status()).toBe(200);
        const row = page.locator('.compact-list-item').filter({hasText:f.name});
        await expect(row).toBeVisible();
        await expect(row).toContainText(/4[,.]250 USD/);
        await row.locator('button.btn-outline-primary').click();
        const modal = page.getByTestId(project ? 'project-budget-form-modal' : 'budget-form-modal');
        await expect(modal).toContainText(/Lưu trữ|Archived/i);
        await modal.locator('input[type=number]').fill('120');
        await modal.getByTestId('modal-primary-action').click();
        await expect(modal).toBeHidden();
        await expect(row).toContainText(/115[,.]750 USD/);
        const field = project ? 'project_sub_category_id' : 'sub_category_id';
        const denied = await csrfRequest(page,'POST',budgets,{headers:{Accept:'application/json'},data:{[field]:f.leaf,amount:120,period_start:'2027-01-01',currency_snapshot:'USD'}});
        expect(denied.status()).toBe(422);
        expect((await denied.json()).errors).toHaveProperty(field);
        if (project) {
            await page.goto(prefix+'/reports');
            await expect(page.getByRole('row').filter({hasText:f.name})).toContainText(/8[,.]500 USD/);
            await expect(page.getByRole('status')).toBeVisible();
            await expect(page.getByTestId('project-report-summary-UNKNOWN')).toHaveCount(0);
        } else {
            const params = new URLSearchParams({search:f.name,date_to:'2026-07-31'});
            await page.goto('/reports/expense?'+params);
            await expect(page.getByRole('row').filter({hasText:f.name+' visible'})).toContainText('USD');
            await expect(page.getByRole('row').filter({hasText:f.name+' outside'})).toHaveCount(0);
            const csv = await page.request.get('/reports/export/expense?'+params);
            expect(csv.ok()).toBeTruthy();
            const body = await csv.text();
            expect(body).toContain(f.name+' visible');
            expect(body).not.toContain(f.name+' outside');
            expect(body).toContain('4.250,USD,settled');
            await page.goto('/reports/expense?search='+encodeURIComponent(f.name+' unreconciled'));
            await expect(page.getByRole('status')).toBeVisible();
            await expect(page.getByRole('row').filter({hasText:f.name+' unreconciled'})).toContainText(/tiền tệ chưa xác định|unknown currency/i);
            await page.goto('/reports/accounts');
            const partial = page.getByRole('row').filter({hasText:f.name+' partial account'});
            await expect(partial.locator('td').nth(1)).toHaveText('—');
            await expect(partial.locator('td').nth(2)).toHaveText('—');
            await expect(partial.locator('td').nth(3)).toContainText(/5[,.]000 USD/);
            const accountCsv = await (await page.request.get('/reports/export/accounts')).text();
            const exported = accountCsv.split(/\r?\n/).find(line => line.includes(f.name+' partial account'));
            expect(exported).toContain(',,,USD,-5.000');
            await expect(page.getByRole('row').filter({hasText:f.name+' legacy account'})).toContainText('—');
            await expect(page.getByRole('row').filter({hasText:f.name+' wallet'})).toContainText(/11[,.]500 USD/);
        }
    });
}
