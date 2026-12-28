import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

const suffix = process.env.E2E_CURRENCY_SCOPE_SUFFIX;
const prefix = process.env.E2E_TEAM_CURRENCY_PREFIX;
const editableProject = process.env.E2E_CURRENCY_EDIT_PROJECT;
const isolated = /^http:\/\/127\.0\.0\.1:\d+$/.test(process.env.E2E_BASE_URL || '');
test.skip(!isolated || !suffix || !prefix, 'Requires isolated scope currency fixtures.');

async function accountForm(page, path, kind, add, currency) {
    await page.goto(path + '/accounts');
    const label = 'Account ' + kind + Date.now();
    await page.getByTestId(add).click();
    const modal = page.getByTestId(kind + 'account-form-modal');
    const name = modal.locator('#' + kind + 'account-name');
    await expect(modal.locator('input[id*="currency"], select[id*="currency"], details')).toHaveCount(0);
    await expect(modal).toContainText(currency);
    await name.fill(label);
    await modal.locator('input[type="number"]').fill(currency === 'USD' ? '1.25' : '25000');
    await modal.getByTestId('modal-primary-action').click();
    await expect(modal).toBeHidden();
    const row = page.getByRole('row').filter({ hasText: label });
    await expect(row).toContainText(currency);
    await row.locator('button[title="Sửa"], button[title="Edit"], [data-testid^="project-account-edit-"]').first().click();
    await expect(modal).toContainText(currency);
    await expect(modal.locator('input[id*="currency"], select[id*="currency"], details')).toHaveCount(0);
    await name.fill(label + ' edited');
    await modal.getByTestId('modal-primary-action').click();
    await expect(modal).toBeHidden();
    await expect(row).toContainText('edited');
}

test('Personal account inherits USD including cents', async ({ page }) => {
    await loginAs(page, prefix + '@example.test');
    await accountForm(page, '/personal/finance', 'personal-', 'personal-account-add', 'USD');
});

test('Org quick setup and Org and Team accounts inherit VND', async ({ page }) => {
    test.setTimeout(180000);
    await loginAs(page, 'p01-owner@example.test');
    const org = '/organizations/TZORG' + suffix;
    await page.goto(org + '/transactions');
    const quick = page.getByTestId('organization-finance-setup');
    await quick.locator('summary').click();
    await expect(quick.locator('#organization-setup-currency')).toHaveCount(0);
    await expect(quick).toContainText('VND');
    const label = 'Quick ' + Date.now();
    await quick.locator('#organization-setup-account-name').fill(label);
    await quick.getByTestId('organization-setup-account-submit').click();
    await expect(quick.locator('#organization-setup-account-name')).toHaveValue('');
    await accountForm(page, org, '', 'account-add-action', 'VND');
    await expect(page.getByRole('row').filter({ hasText: label })).toContainText('VND');
    await accountForm(page, '/teams/tzteam' + suffix, 'team-', 'team-account-add', 'VND');
});

test('Project manager cannot see balances without permission, authorized manager can edit', async ({ page }) => {
    test.skip(!editableProject, 'Requires a second project with accounts.balance.view.');
    await loginAs(page, 'p01-owner@example.test');
    await page.goto('/projects/TZPROJ' + suffix + '/accounts');
    await page.getByTestId('project-account-add-action').click();
    const modal = page.getByTestId('project-account-form-modal');
    await expect(modal).toContainText('VND');
    const label = 'Limited ' + Date.now();
    await modal.locator('#project-account-name').fill(label);
    await modal.getByTestId('modal-primary-action').click();
    await expect(modal).toBeHidden();
    const limited = page.getByRole('row').filter({ hasText: label });
    await expect(limited).toContainText('—');
    await expect(limited.locator('[data-testid^="project-account-edit-"]')).toHaveCount(0);
    await accountForm(page, '/projects/' + editableProject, 'project-', 'project-account-add-action', 'VND');
});
