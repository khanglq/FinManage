import { expect, test } from '@playwright/test';
import { login } from './support.js';

test('Team split entry opens the expense allocation editor', async ({ page }) => {
    const code = process.env.E2E_TEAM_CODE;
    if (!code) throw new Error('Set E2E_TEAM_CODE to an active Team owned by the test account.');
    await login(page);
    const base = `/teams/${encodeURIComponent(code)}`;
    expect((await page.goto(`${base}/splits`)).status()).toBe(200);
    await expect(page).toHaveURL(new RegExp(`${base}/transactions$`));
    await page.getByTestId('team-transaction-add').click();
    await expect(page.getByTestId('team-splits-enabled')).toBeVisible();
    await page.getByTestId('team-splits-enabled').check();
    await expect(page.getByTestId('team-select-all-members')).toBeVisible();
});
