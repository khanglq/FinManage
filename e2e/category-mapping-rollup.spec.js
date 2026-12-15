import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { csrfRequest, loginAs, selectAppOption } from './support.js';

const today = '2026-07-06';
let fixture;

test.describe.serial('category mapping roll-up reports', () => {
    test.setTimeout(180000);

    test.beforeEach(() => {
        fixture = loadFixture();
    });

    test('E2E-ROLLUP-001 - Mapping Override And Unmapped Workflow', async ({ page }) => {
        const suffix = uniqueSuffix();
        const mappedName = `E2E mapped labor ${suffix}`;
        const unmappedName = `E2E unmapped materials ${suffix}`;
        const categoryName = `E2E Rollup ${suffix}`;
        const laborName = `Labor ${suffix}`;
        const materialsName = `Materials ${suffix}`;

        await loginAs(page, 'project.manager@example.test');
        await page.goto(`/projects/${fixture.projects.factoryA.code}/categories`);
        await page.getByTestId('project-category-add-action').click();
        const categoryForm = page.getByTestId('project-category-form-modal');
        await categoryForm.locator('#project-category-name').fill(categoryName);
        const createResponse = waitForAction(page, `/projects/${fixture.projects.factoryA.code}/categories`, 'POST');
        await categoryForm.getByTestId('modal-primary-action').click();
        await createResponse;
        await expect(categoryForm).toHaveCount(0);
        const laborId = await createLocalSubCategory(page, categoryName, laborName);
        const materialsId = await createLocalSubCategory(page, categoryName, materialsName);
        await createProjectTransaction(page, mappedName, laborId, '111.000');
        await createProjectTransaction(page, unmappedName, materialsId, '222.000');

        await loginAs(page, 'admin@example.test');
        await createMapping(page, new RegExp(`FACTORY-A.*${categoryName}.*${laborName}`, 'i'), /Expense.*Labor/i);

        await page.goto('/organizations/default-organization/roll-up-report?date_from=2026-07-01&date_to=2026-07-31');
        await expect(page.getByTestId('rollup-transaction-row').filter({ hasText: mappedName })).toContainText(/mapping/i);
        await expect(page.getByTestId('rollup-transaction-row').filter({ hasText: unmappedName })).toContainText(/unmapped/i);

        await setOverride(page, mappedName, /Expense.*Materials/i);
        await expect(page.getByTestId('rollup-transaction-row').filter({ hasText: mappedName })).toContainText(/override/i);

        await createMapping(page, new RegExp(`FACTORY-A.*${categoryName}.*${materialsName}`, 'i'), /Expense.*Materials/i);
        await page.goto('/organizations/default-organization/roll-up-report?date_from=2026-07-01&date_to=2026-07-31');
        await expect(page.getByTestId('rollup-transaction-row').filter({ hasText: unmappedName })).toContainText(/mapping/i);
        await expect(page.getByTestId('rollup-transaction-row').filter({ hasText: mappedName })).toContainText(/override/i);

        await page.goto('/organizations/default-organization/reports/categories?scope=project_only');
        const response = await page.request.get('/organizations/default-organization/reports/categories?scope=project_only');
        expect(response.status()).toBe(200);
        const html = await response.text();
        const report = await page.evaluate((documentHtml) => {
            const root = new DOMParser().parseFromString(documentHtml, 'text/html');
            const payload = root.querySelector('script[data-page="app"]');
            if (!payload) throw new Error('Missing Inertia page payload');
            return JSON.parse(payload.textContent).props;
        }, html);
        const materials = report.rows.find((row) => row.sub_category_id === fixture.categories.commonMaterials.id);
        expect(materials.transactions.map((item) => item.name)).toEqual(expect.arrayContaining([mappedName, unmappedName]));
        const labor = report.rows.find((row) => row.sub_category_id === fixture.categories.commonLabor.id);
        expect(labor?.transactions.map((item) => item.name) || []).not.toContain(mappedName);
        await expect(page.locator('tbody tr').filter({ hasText: 'Materials' }).first()).toBeVisible();
    });
});

function loadFixture() {
    const fixtureFile = process.env.E2E_PROJECT_FIXTURE_FILE;
    if (!fixtureFile || !path.isAbsolute(fixtureFile)) throw new Error('Set E2E_PROJECT_FIXTURE_FILE to the prepared fixture for the target database.');
    return JSON.parse(readFileSync(fixtureFile, 'utf8'));
}

async function createProjectTransaction(page, name, projectSubCategoryId, amount) {
    const response = await csrfRequest(page, 'POST', `/projects/${fixture.projects.factoryA.code}/transactions`, {
        form: {
            account_id: String(fixture.accounts.factoryACash.id),
            sub_category_id: String(projectSubCategoryId),
            type: 'expense',
            name,
            amount,
            transaction_date: today,
            due_date: '',
            reference: '',
            description: '',
        },
    });

    expect(response.status()).toBe(302);
}

async function createLocalSubCategory(page, categoryName, name) {
    await page.getByTestId('project-sub-category-add-action').click();
    const form = page.getByTestId('project-sub-category-form-modal');
    await selectAppOption(page, 'project-sub-category-parent-select', categoryName);
    await form.locator('#project-sub-category-name').fill(name);
    const response = waitForAction(page, `/projects/${fixture.projects.factoryA.code}/sub-categories`, 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
    await expect(form).toHaveCount(0);
    const node = page.locator('[data-testid^="sub-category-node-"]').filter({ hasText: name }).first();
    await expect(node).toBeVisible();
    return (await node.getAttribute('data-testid')).match(/\d+$/)[0];
}

async function createMapping(page, sourcePattern, targetPattern) {
    await page.goto('/organizations/default-organization/category-mappings');
    await expect(page.getByTestId('organization-category-mapping-form')).toBeVisible();
    await selectAppOption(page, 'mapping-source-sub-category-select', sourcePattern);
    await selectAppOption(page, 'mapping-target-sub-category-select', targetPattern);
    await page.getByTestId('mapping-effective-from').fill('2026-07-01');

    const response = waitForAction(page, '/organizations/default-organization/category-mappings', 'POST');
    await page.getByTestId('mapping-submit').click();
    await response;
    await expect(page.getByTestId('category-mapping-row').first()).toBeVisible();
}

async function setOverride(page, transactionName, targetPattern) {
    const transactionRow = page.getByTestId('rollup-transaction-row').filter({ hasText: transactionName });
    await expect(transactionRow).toBeVisible();
    await transactionRow.locator('[data-testid^="override-target-"]').click();
    const option = page.locator('.multiselect-dropdown:not(.is-hidden) .multiselect-option').filter({ hasText: targetPattern }).first();
    await expect(option).toBeVisible();
    await option.click();

    const response = waitForAction(page, '/organizations/default-organization/transaction-category-overrides', 'POST');
    await transactionRow.locator('[data-testid^="override-save-"]').click();
    await response;
}

async function waitForAction(page, urlPart, method) {
    const response = await page.waitForResponse(
        (candidate) => candidate.url().includes(urlPart) && candidate.request().method() === method,
        { timeout: 30000 },
    );
    expect(response.status()).toBeLessThan(400);

    return response;
}

function uniqueSuffix() {
    return `${Date.now()}-${Math.floor(Math.random() * 1000)}`;
}
