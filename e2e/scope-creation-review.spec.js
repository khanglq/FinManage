import { expect, test as base } from '@playwright/test';
import { readFile } from 'node:fs/promises';
import { loginAs, selectAppOption } from './support.js';

const test = process.env.FINMANAGE_E2E_CDP_URL ? base.extend({
    browser: async ({ playwright }, use) => {
        const browser = await playwright.chromium.connectOverCDP(process.env.FINMANAGE_E2E_CDP_URL);
        try { await use(browser); } finally { await browser.close(); }
    },
    context: async ({ browser }, use) => {
        const context = browser.contexts()[0];
        if (!context) throw new Error('A visible browser context is required for CDP testing.');
        await use(context);
    },
    page: async ({ context }, use) => {
        const page = context.pages().find(item => item.url().startsWith(process.env.E2E_BASE_URL || 'https://finmanage.dev'))
            || context.pages().find(item => item.url() === 'about:blank') || await context.newPage();
        await use(page);
    },
}) : base;
if (process.env.FINMANAGE_E2E_CDP_URL) {
    test.use({ trace: 'off', screenshot: 'off', actionTimeout: 15000, navigationTimeout: 30000 });
}

test('review and edit each scope before exactly one creation request', async ({ page }) => {
    test.setTimeout(180000);
    if (process.env.FINMANAGE_REVIEW_COOKIE_FILE) {
        const cookie = JSON.parse(await readFile(process.env.FINMANAGE_REVIEW_COOKIE_FILE, 'utf8'));
        await page.context().addCookies([{ ...cookie, url: process.env.E2E_BASE_URL || 'https://finmanage.dev' }]);
    } else {
        await loginAs(page, 'p01-owner@example.test');
    }

    const suffix = String(Date.now());
    const goto = path => page.goto(new URL(path, process.env.E2E_BASE_URL || 'https://finmanage.dev').href);
    const orgCode = `RORG${suffix}`;
    const teamCode = `rteam${suffix}`;
    const projectCode = `RPROJ${suffix}`;
    const posts = [];
    page.on('request', request => {
        const path = new URL(request.url()).pathname;
        if (request.method() === 'POST' && ['/organizations', '/teams', '/projects'].includes(path)) posts.push(path);
    });

    await goto('/organizations/create');
    await page.locator('#organization-name').fill(`Review organization ${suffix}`);
    await page.locator('#organization-code').fill(orgCode);
    await page.locator('#organization-description').fill('Review description');
    await page.locator('#organization-timezone').locator('xpath=ancestor::details').locator('summary').click();
    await page.locator('#organization-currency').selectOption('USD');
    await selectAppOption(page, 'organization-timezone', 'America/New_York');
    await page.getByTestId('scope-review-submit').click();
    const review = page.getByTestId('scope-creation-review');
    await expect(review).toContainText('America/New_York');
    await expect(review).toContainText('USD');
    expect(posts).toEqual([]);
    await page.getByTestId('scope-review-back').click();
    await expect(page.locator('#organization-code')).toHaveValue(orgCode);
    await page.locator('#organization-name').fill(`Reviewed organization ${suffix}`);
    await page.getByTestId('scope-review-submit').click();
    await expect(review).toContainText(`Reviewed organization ${suffix}`);
    expect(posts).toEqual([]);
    await page.getByTestId('scope-review-submit').click();
    await expect(page).toHaveURL(new RegExp(`/organizations/${orgCode}$`));
    expect(posts.filter(path => path === '/organizations')).toHaveLength(1);

    await goto('/teams');
    await page.getByTestId('team-create-action').click();
    const team = page.getByTestId('team-form-modal');
    await team.getByTestId('team-name').fill(`Review team ${suffix}`);
    await team.getByTestId('team-code').fill(teamCode);
    await team.locator('#team-timezone').locator('xpath=ancestor::details').locator('summary').click();
    await team.locator('#team-currency').selectOption('USD');
    await selectAppOption(page, 'team-timezone', 'Asia/Tokyo');
    await team.getByTestId('modal-primary-action').click();
    await expect(team.getByTestId('scope-creation-review')).toContainText('Asia/Tokyo');
    await expect(team.getByTestId('scope-creation-review')).toContainText('USD');
    expect(posts.filter(path => path === '/teams')).toHaveLength(0);
    await team.getByTestId('modal-back-action').click();
    await expect(team.getByTestId('team-code')).toHaveValue(teamCode);
    await team.getByTestId('team-name').fill(`Reviewed team ${suffix}`);
    await team.getByTestId('modal-primary-action').click();
    await team.getByTestId('modal-primary-action').click();
    await expect(page).toHaveURL(new RegExp(`/teams/${teamCode}$`));
    expect(posts.filter(path => path === '/teams')).toHaveLength(1);

    await goto('/projects');
    await page.getByTestId('project-create-action').click();
    const project = page.getByTestId('project-form-modal');
    await project.locator('#project-organization').selectOption({ label: `Reviewed organization ${suffix} (${orgCode})` });
    await project.locator('#project-name').fill(`Review project ${suffix}`);
    await project.locator('#project-code').fill(projectCode);
    await project.getByTestId('modal-primary-action').click();
    await expect(project.getByTestId('scope-creation-review')).toContainText('America/New_York');
    expect(posts.filter(path => path === '/projects')).toHaveLength(0);
    await project.getByTestId('modal-back-action').click();
    await expect(project.locator('#project-code')).toHaveValue(projectCode);
    await project.locator('#project-name').fill(`Reviewed project ${suffix}`);
    await project.getByTestId('modal-primary-action').click();
    await project.getByTestId('modal-primary-action').click();
    await expect(project).toHaveCount(0);
    await expect(page.getByRole('row').filter({ hasText: projectCode })).toBeVisible();
    expect(posts.filter(path => path === '/projects')).toHaveLength(1);
});

test('Project duplicate code returns to the draft and can be corrected', async ({ page }) => {
    test.setTimeout(120000);
    if (process.env.FINMANAGE_REVIEW_COOKIE_FILE) {
        const cookie = JSON.parse(await readFile(process.env.FINMANAGE_REVIEW_COOKIE_FILE, 'utf8'));
        await page.context().addCookies([{ ...cookie, url: process.env.E2E_BASE_URL || 'https://finmanage.dev' }]);
    } else {
        await loginAs(page, 'p01-owner@example.test');
    }
    const suffix = String(Date.now());
    const orgCode = `ERRORG${suffix}`;
    const projectCode = `ERRPROJ${suffix}`;
    const repairedCode = `FIXPROJ${suffix}`;
    const goto = path => page.goto(new URL(path, process.env.E2E_BASE_URL || 'https://finmanage.dev').href);
    await goto('/organizations/create');
    await page.locator('#organization-name').fill(`Error review organization ${suffix}`);
    await page.locator('#organization-description').fill('Error handling fixture');
    await page.locator('#organization-code').fill(orgCode);
    await page.getByTestId('scope-review-submit').click();
    await page.getByTestId('scope-review-submit').click();
    await expect(page).toHaveURL(new RegExp(`/organizations/${orgCode}$`));

    await goto('/projects');
    async function openDraft(name, code) {
        await page.getByTestId('project-create-action').click();
        const modal = page.getByTestId('project-form-modal');
        await modal.locator('#project-organization').selectOption({ label: `Error review organization ${suffix} (${orgCode})` });
        await modal.locator('#project-name').fill(name);
        await modal.locator('#project-code').fill(code);
        await modal.getByTestId('modal-primary-action').click();
        await expect(modal.getByTestId('scope-creation-review')).toBeVisible();
        return modal;
    }
    let modal = await openDraft(`Original ${suffix}`, projectCode);
    await modal.getByTestId('modal-primary-action').click();
    await expect(modal).toHaveCount(0);
    modal = await openDraft(`Retained draft ${suffix}`, projectCode);
    await modal.getByTestId('modal-primary-action').click();
    await expect(modal.locator('#project-code')).toHaveValue(projectCode);
    await expect(modal.locator('#project-name')).toHaveValue(`Retained draft ${suffix}`);
    await expect(modal.locator('.invalid-feedback')).toBeVisible();
    await modal.locator('#project-code').fill(repairedCode);
    await modal.getByTestId('modal-primary-action').click();
    await expect(modal.getByTestId('scope-creation-review')).toContainText(repairedCode);
    await modal.getByTestId('modal-primary-action').click();
    await expect(modal).toHaveCount(0);
    await expect(page.getByRole('row').filter({ hasText: repairedCode })).toBeVisible();
    await expect(page.getByRole('row').filter({ hasText: projectCode })).toHaveCount(1);
});
