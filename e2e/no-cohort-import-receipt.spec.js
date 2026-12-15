import { expect, test } from '@playwright/test';
import { csrfRequest, login } from './support.js';

test('Project import and receipt work without the historical cohort', async ({ page }) => {
    test.setTimeout(120000);
    const base = '/projects/E2E-1796477189402/transactions';
    const suffix = Date.now();
    await login(page);
    await page.goto(base);
    const csv = `account_id,sub_category_id,type,name,amount,transaction_date,due_date,reference,description\n590,877,expense,Import ${suffix},100,2026-12-05,,,`;
    const preview = await csrfRequest(page, 'POST', `${base}/import/preview`, {
        headers: { Accept: 'application/json' },
        multipart: { csvfile: { name: 'import.csv', mimeType: 'text/csv', buffer: Buffer.from(csv) } },
    });
    expect(preview.status()).toBe(201);
    const batch = await preview.json();
    expect(batch.status).toBe('ready');
    const commit = await csrfRequest(page, 'POST', `${base}/import/${batch.id}/commit`, {
        headers: { Accept: 'application/json' }, data: { digest: batch.digest },
    });
    expect(commit.status()).toBe(200);
    expect((await commit.json()).status).toBe('committed');
    const name = `Receipt ${suffix}`;
    const created = await csrfRequest(page, 'POST', base, { multipart: {
        account_id: '590', sub_category_id: '877', type: 'expense', name, amount: '100', transaction_date: '2026-12-05',
        receipt: { name: 'receipt.png', mimeType: 'image/png', buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p9sAAAAASUVORK5CYII=', 'base64') },
    } });
    expect(created.status()).toBe(302);
    await page.goto(`${base}?search=${encodeURIComponent(name)}`);
    const row = page.getByRole('row').filter({ hasText: name });
    const link = row.locator('a[data-testid^="project-transaction-receipt-"]');
    await expect(link).toBeVisible();
    expect((await page.request.get(await link.getAttribute('href'))).status()).toBe(200);
});
