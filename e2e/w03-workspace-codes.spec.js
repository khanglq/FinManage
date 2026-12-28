import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test('Organization and Team URLs use codes and enforce membership', async ({ page }) => {
    test.setTimeout(120000);
    const suffix = `${Date.now()}`;
    const organizationCode = `ORG-${suffix}`;
    const teamCode = `team-${suffix}`;
    await loginAs(page, 'admin@example.test');
    await page.goto('/organizations/create');
    await page.locator('#organization-name').fill(`Code Organization ${suffix}`);
    await page.locator('#organization-description').fill('Organization code test profile');
    await page.locator('#organization-code').fill(organizationCode);
    await page.getByTestId('organization-create-form').locator('button[type=submit]').click();
    await expect(page.getByTestId('scope-creation-review')).toBeVisible();
    await page.getByTestId('organization-create-form').locator('button[type=submit]').click();
    await expect(page).toHaveURL(new RegExp(`/organizations/${organizationCode}$`));
    await page.reload();
    await expect(page.getByRole('link', { name: /thêm (?:project|dự án)|add project/i })).toHaveAttribute('href', new RegExp(`organization_code=${organizationCode}`));
    await page.goto('/teams');
    await page.getByTestId('team-create-action').click();
    const form = page.getByTestId('team-form-modal');
    await form.getByTestId('team-name').fill(`Code Team ${suffix}`);
    await form.getByTestId('team-code').fill(teamCode);
    await form.getByTestId('modal-primary-action').click();
    await expect(form.getByTestId('scope-creation-review')).toBeVisible();
    await form.getByTestId('modal-primary-action').click();
    await expect(page).toHaveURL(new RegExp(`/teams/${teamCode}$`));
    await page.reload();
    await loginAs(page, 'outsider@example.test');
    expect((await page.request.get(`/organizations/${organizationCode}`)).status()).toBe(404);
    expect((await page.request.get(`/teams/${teamCode}`)).status()).toBe(404);
});

test('Organization owner can open direct transactions from its overview', async ({ page }) => {
    const organizationCode = `ORG-OVERVIEW-${Date.now()}`;
    await loginAs(page, 'admin@example.test', process.env.E2E_ADMIN_PASSWORD || 'password');
    await page.goto('/organizations/create');
    await page.locator('#organization-name').fill(`Organization overview ${organizationCode}`);
    await page.locator('#organization-description').fill('Organization overview test profile');
    await page.locator('#organization-code').fill(organizationCode);
    await page.getByTestId('organization-create-form').locator('button[type=submit]').click();
    await expect(page.getByTestId('scope-creation-review')).toBeVisible();
    await page.getByTestId('organization-create-form').locator('button[type=submit]').click();
    await expect(page).toHaveURL(new RegExp(`/organizations/${organizationCode}$`), { timeout: 30000 });
    const direct = page.getByTestId('organization-direct-finance-link');
    await expect(direct).toHaveAttribute('href', `/organizations/${organizationCode}/transactions`);
    await expect(page.getByText(/chưa bật tài chính trực tiếp|direct organization finance is not enabled/i)).toHaveCount(0);
    await direct.click();
    await expect(page).toHaveURL(new RegExp(`/organizations/${organizationCode}/transactions$`), { timeout: 30000 });
});


test('default Organization is available by code to a system administrator', async ({ page }) => {
    await loginAs(page, 'admin@example.test');
    const response = await page.goto('/organizations/default-organization');
    expect(response.status()).toBe(200);
    await expect(page.getByTestId('scope-switcher-trigger')).toContainText('Default Organization');
    await expect(page.locator('a[href="/organizations/default-organization/roll-up-report"]').first()).toBeVisible();
});
