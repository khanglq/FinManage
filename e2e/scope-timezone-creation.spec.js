import { expect, test } from '@playwright/test';
import { loginAs, selectAppOption } from './support.js';

test.use({ timezoneId: 'Pacific/Honolulu' });

test('new workspaces keep their selected or inherited business timezones', async ({ page }) => {
    test.setTimeout(180000);
    const suffix = process.env.FINMANAGE_TZ_E2E_SUFFIX;
    expect(suffix).toMatch(/^\d+$/);
    const orgCode = `TZORG${suffix}`;
    const teamCode = `tzteam${suffix}`;
    const projectCode = `TZPROJ${suffix}`;

    await loginAs(page, 'p01-owner@example.test');
    await page.goto('/organizations/create');
    await page.locator('#organization-name').fill(`Timezone organization ${suffix}`);
    await page.locator('#organization-description').fill('Timezone organization profile');
    await page.locator('#organization-code').fill(orgCode);
    await page.locator('#organization-timezone').locator('xpath=ancestor::details').locator('summary').click();
    await page.locator('#organization-currency').selectOption('USD');
    await selectAppOption(page, 'organization-timezone', 'America/Los_Angeles');
    await page.getByTestId('organization-create-form').locator('button[type=submit]').click();
    await expect(page.getByTestId('scope-creation-review')).toContainText('America/Los_Angeles');
    await page.getByTestId('organization-create-form').locator('button[type=submit]').click();
    await expect(page).toHaveURL(new RegExp(`/organizations/${orgCode}$`));

    await page.goto('/teams');
    await page.getByTestId('team-create-action').click();
    const teamForm = page.getByTestId('team-form-modal');
    await teamForm.getByTestId('team-name').fill(`Timezone team ${suffix}`);
    await teamForm.getByTestId('team-code').fill(teamCode);
    await teamForm.locator('#team-timezone').locator('xpath=ancestor::details').locator('summary').click();
    await expect(teamForm.locator('#team-currency')).toHaveValue('');
    await teamForm.locator('#team-currency').selectOption('USD');
    await selectAppOption(page, 'team-timezone', 'Asia/Tokyo');
    await teamForm.getByTestId('modal-primary-action').click();
    await expect(teamForm.getByTestId('scope-creation-review')).toContainText('Asia/Tokyo');
    await teamForm.getByTestId('modal-primary-action').click();
    await expect(page).toHaveURL(new RegExp(`/teams/${teamCode}$`));

    await page.goto('/projects');
    await page.getByTestId('project-create-action').click();
    const projectForm = page.getByTestId('project-form-modal');
    await projectForm.locator('#project-organization').selectOption({ label: `Timezone organization ${suffix} (${orgCode})` });
    await projectForm.locator('#project-timezone').locator('xpath=ancestor::details').locator('summary').click();
    await expect(projectForm.locator('.form-text').filter({ hasText: 'America/Los_Angeles' })).toBeVisible();
    await projectForm.locator('#project-currency').selectOption('USD');
    await projectForm.locator('#project-name').fill(`Timezone project ${suffix}`);
    await projectForm.locator('#project-code').fill(projectCode);
    await projectForm.getByTestId('modal-primary-action').click();
    await expect(projectForm.getByTestId('scope-creation-review')).toContainText('America/Los_Angeles');
    const created = page.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === '/projects');
    await projectForm.getByTestId('modal-primary-action').click();
    expect((await created).status()).toBe(302);
    await expect(projectForm).toHaveCount(0);
    await expect(page.getByRole('row').filter({ hasText: projectCode })).toBeVisible();

    // A device clock/timezone differing from the server must not choose the date.
    await page.clock.setFixedTime(new Date('2040-06-02T00:10:00Z'));
    for (const path of [`/organizations/${orgCode}`, `/teams/${teamCode}`, `/projects/${projectCode}`]) {
        await page.goto(path + '/settings');
        await expect(page.locator('#scope-currency')).toBeHidden();
        await page.getByTestId('scope-timezone').locator('summary').click();
        const currency = page.locator('#scope-currency');
        await expect(currency).toHaveValue('USD');
        await currency.selectOption('VND');
        const saved = page.waitForResponse(r => r.request().method() === 'PATCH' && r.url().endsWith('/currency'));
        await page.getByTestId('scope-currency-save').click();
        expect((await saved).status()).toBe(303);
        await expect(page.getByTestId('scope-currency-save')).toBeDisabled();
        await page.reload();
        await page.getByTestId('scope-timezone').locator('summary').click();
        await expect(currency).toHaveValue('VND');
    }
    await page.goto(`/projects/${projectCode}/settings`);
    await page.getByTestId('scope-timezone').locator('summary').click();
    await expect(page.getByTestId('scope-timezone')).toContainText('America/Los_Angeles');
    await page.goto(`/projects/${projectCode}/transactions`);
    await expect(page.getByTestId('scope-timezone')).toHaveCount(0);
    await expect(page.locator('#scope-currency')).toHaveCount(0);
    const scopeToday = await page.evaluate(() => JSON.parse(document.querySelector('script[data-page="app"]').textContent).props.activeScope.businessToday);
    expect(scopeToday).toMatch(/^\d{4}-\d{2}-\d{2}$/);
    expect(scopeToday.startsWith('2040')).toBe(false);
    await page.getByTestId('project-transaction-add-action').click();
    await expect(page.locator('#project-transaction-date input, input#project-transaction-date')).toHaveValue(scopeToday);
});
