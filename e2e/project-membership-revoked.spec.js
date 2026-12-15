import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { expect, test } from '@playwright/test';
import { csrfRequest, loginAs } from './support.js';

test('an open Project tab loses access after its membership is removed even if its role remains', async ({ page }) => {
    const fixture = process.env.E2E_REVOKED_MEMBER_FIXTURE
        || fileURLToPath(new URL('./fixtures/revoke-project-membership.py', import.meta.url));
    if (!process.env.E2E_REVOKED_MEMBER_DB && !process.env.E2E_REVOKED_MEMBER_FIXTURE) {
        throw new Error('Set E2E_REVOKED_MEMBER_DB to the prepared isolated SQLite fixture.');
    }
    await loginAs(page, 'e2e-membership-revoked-20261206@example.test');
    const url = '/projects/E2E-1783143216030/accounts';
    expect((await page.goto(url)).status()).toBe(200);
    await expect(page.getByTestId('project-account-add-action')).toBeVisible();
    execFileSync('python', [fixture], { stdio: 'pipe', timeout: 15000 });
    const response = await csrfRequest(page, 'POST', url, { form: {
        name: 'E2E removed membership must not create', opening_balance: '0.000', type: 'cash', currency: 'VND', is_active: '1',
    } });
    expect(response.status()).toBe(404);
    expect((await page.goto(url)).status()).toBe(404);
    const index = await page.goto('/projects');
    if (index.status() === 200) await expect(page.getByText('E2E-1783143216030', { exact: true })).toHaveCount(0);
    else expect(index.status()).toBe(404);
});
