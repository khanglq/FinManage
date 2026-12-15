import {expect, test} from '@playwright/test';
import {execFileSync} from 'node:child_process';
import {loginAs} from '../../../e2e/support.js';

let fixture;
test.beforeAll(async ({request}) => {
    const environment = await request.get('/__w03_test_environment');
    expect(environment.ok()).toBeTruthy();
    expect((await environment.json()).db).toBe(process.env.DB_DATABASE);
    fixture = JSON.parse(execFileSync(process.env.E2E_PHP_BINARY, ['tests/browser/history-reports/k02-fixture.php']));
});

for (const profile of ['full', 'partial', 'no-balance']) {
    test('K02 account report and CSV for ' + profile, async ({page}) => {
        const full = profile === 'full';
        const movement = profile === 'partial' ? '-100000.000' : '-500000.000';
        await loginAs(page, fixture.emails[profile]);
        await page.goto('/reports/accounts');
        await page.locator('#account-from').fill('2026-07-01');
        await page.locator('#account-to').fill('2026-07-31');
        const loaded = page.waitForResponse(r => r.request().isNavigationRequest() && r.url().includes('date_to=2026-07-31'));
        await page.locator('form[action="/reports/accounts"] button').click();
        await page.waitForURL(/date_to=2026-07-31/);
        const row = page.getByRole('row').filter({hasText: fixture.name}).first();
        const response = await loaded;
        expect(response.status()).toBe(200);
        const props = await page.evaluate(html => {
            const document = new DOMParser().parseFromString(html, 'text/html');
            return JSON.parse(document.querySelector('script[data-page="app"]').textContent).props;
        }, await response.text());
        const data = props.accounts.find(account => account.name === fixture.name);
        expect(data.visible_movement).toBe(movement);
        if (full) {
            expect(data.opening_balance).toBe('1000000.000');
            expect(data.current_balance).toBe('500000.000');
            await expect(row.locator('td').nth(2)).toContainText('VND');
        } else {
            expect(data).not.toHaveProperty('opening_balance');
            expect(data).not.toHaveProperty('current_balance');
            await expect(row.locator('td').nth(1)).toHaveText('\u2014');
            await expect(row.locator('td').nth(2)).toHaveText('\u2014');
        }
        const href = await page.locator('a[href*="/reports/export/accounts"]').getAttribute('href');
        const csv = await page.request.get(href);
        expect(csv.ok()).toBeTruthy();
        const line = (await csv.text()).split(/\r?\n/).find(item => item.startsWith(fixture.name+','));
        expect(line).toContain('VND,'+movement+',2026-07-01,2026-07-31,settled');
        if (full) expect(line).toContain('1000000.000,500000.000');
        else expect(line).not.toContain('1000000.000');
    });
}
