import { expect, test } from '@playwright/test';
import { login } from './support.js';

test('a team owner can open the roles page on dev', async ({ page }) => {
    const code = process.env.E2E_TEAM_CODE;
    if (!code) throw new Error('Set E2E_TEAM_CODE to an existing active Team owned by the test account.');
    const assetErrors = [];
    page.on('response', (response) => {
        if (response.status() >= 400 && /\.(?:png|jpe?g|svg|css|js)(?:\?|$)/i.test(response.url())) assetErrors.push(response.url());
    });
    await login(page);
    expect((await page.goto(`/teams/${encodeURIComponent(code)}/roles`)).status()).toBe(200);
    await expect(page.getByTestId('team-roles-form')).toBeVisible();
    await expect(page.getByTestId('team-role-selector').locator('option[data-role-key="team-owner"]')).toHaveCount(1);
    await expect(page.getByTestId('team-role-selector').locator('option[data-role-key="team-member"]')).toHaveCount(1);
    const settingsLink = page.getByRole('complementary', { name: 'Điều hướng chính' }).getByRole('link', { name: 'Cài đặt nhóm' });
    await expect(settingsLink).toHaveAttribute('href', `/teams/${encodeURIComponent(code)}/settings`);
    await settingsLink.click();
    await expect(page.getByTestId('team-contribution-settings-form')).toBeVisible();
    expect((await page.goto(`/teams/${encodeURIComponent(code)}/accounts`)).status()).toBe(200);
    expect(assetErrors).toEqual([]);
});
