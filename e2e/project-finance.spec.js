import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { csrfRequest, loginAs, selectAppOption, setLanguage } from './support.js';

const today = '2026-07-18';
let fixture;

test.describe('project finance management', () => {
    test.setTimeout(120000);

    test.beforeEach(async ({ page }) => {
        fixture = loadFixture();
    });

    test('E2E-PROJ-001 - Sidebar Shows Project Section For Authorized User', async ({ page }) => {
        await loginAs(page, 'project.manager@example.test');
        await page.goto('/dashboard');

        await page.getByTestId('scope-switcher-trigger').click();
        await expect(page.getByTestId('scope-switcher').locator(`a[href="${projectPath('factoryA')}"]`)).toBeVisible();
        await expect(page.getByTestId('nav-link-settings')).toHaveCount(0);
    });

    test('E2E-PROJ-002 - Outsider Cannot See Project Section', async ({ page }) => {
        await loginAs(page, 'outsider@example.test');
        await page.goto('/dashboard');

        await page.getByTestId('scope-switcher-trigger').click();
        await expect(page.getByTestId('scope-switcher').locator(`a[href="${projectPath('factoryA')}"]`)).toHaveCount(0);
        const response = await page.goto('/projects', { waitUntil: 'domcontentloaded' });
        expect([403, 404]).toContain(response.status());
        await expect(page.getByText('Factory A')).toHaveCount(0);
        await expect(page.getByText('Factory B')).toHaveCount(0);
    });

    test('E2E-PROJ-003 - Personal landing keeps Project transactions in the Project workspace', async ({ page }) => {
        await loginAs(page, 'project.manager@example.test');
        await page.goto('/dashboard');
        await expect(page).toHaveURL(/\/personal\/finance$/);
        await expect(page.getByTestId('nav-link-personal-transactions')).toBeVisible();
        await expect(page.getByText('E2E Factory A contractor', { exact: true })).toHaveCount(0);
        await page.goto(`${projectPath('factoryA')}/transactions`);
        await expect(page.getByText('E2E Factory A contractor', { exact: true })).toBeVisible();
    });

    test('E2E-PROJ-004 - Project List Shows Accessible Projects Only', async ({ page }) => {
        await loginAs(page, 'project.manager@example.test');
        await page.goto('/projects');

        await expect(page.getByTestId('project-list-page')).toBeVisible();
        await expect(page.getByTestId('project-table')).toContainText('Factory A');
        await expect(page.getByTestId('project-table')).not.toContainText('Factory B');
        await expect(page.getByTestId('project-create-action')).toHaveCount(0);
    });

    test('E2E-PROJ-004B - Project Filters Keep Usable Select Width And Aligned Actions', async ({ page }) => {
        await page.setViewportSize({ width: 640, height: 900 });
        await loginAs(page, 'project.manager@example.test');
        await page.goto('/projects');

        await expect(page.getByTestId('project-list-filters')).toBeVisible();
        await expect(page.getByTestId('project-table')).not.toContainText(/Đang dùng|Tạm ẩn|In use|Hidden/i);
        await expect(page.getByTestId('project-status-filter')).toContainText(/Dự án hiện tại|Current projects/i);
        await expectSelectUsable(page, 'project-status-filter', 180);
        await expectToolbarControlCentersAligned(page, 'project-status-filter', 'project-filter-action');
        await expectToolbarControlCentersAligned(page, 'project-status-filter', 'project-reset-filter-action');
    });

    test('E2E-PROJ-005 - Admin Creates Project', async ({ page }) => {
        const suffix = Date.now();
        const projectName = `Warehouse Expansion ${suffix}`;
        const projectCode = `WAREHOUSE-${suffix}`;

        await loginAs(page, 'admin@example.test');
        await page.goto('/projects');
        await page.getByTestId('project-create-action').click();

        const form = page.getByTestId('project-form-modal');
        await expect(form).toBeVisible();
        await form.locator('#project-organization').selectOption({ label: 'Default Organization (default-organization)' });
        await form.locator('#project-name').fill(projectName);
        await form.locator('#project-code').fill(projectCode);
        await form.locator('#project-description').fill('Warehouse expansion rollout');
        await form.locator('#project-starts-at').fill('2026-08-01');
        await form.locator('#project-ends-at').fill('2026-12-31');

        await form.getByTestId('modal-primary-action').click();
        await expect(form.getByTestId('scope-creation-review')).toBeVisible();
        const response = waitForAction(page, '/projects', 'POST');
        await form.getByTestId('modal-primary-action').click();
        await response;
        await expect(form).toHaveCount(0, { timeout: 60000 });
        await expect(page.getByRole('row').filter({ hasText: projectName })).toBeVisible();
        await page.getByRole('link', { name: projectName }).click();
        await expect(page.getByTestId('scope-switcher-trigger')).toContainText(projectName);
    });

    test('E2E-PROJ-006 - Project Workspace Context Is Clear', async ({ page }) => {
        await loginAs(page, 'project.manager@example.test');
        await page.goto(projectPath('factoryA'));

        await expect(page.getByTestId('scope-switcher-trigger')).toContainText('Factory A');
        await expect(page.getByTestId('project-dashboard-kpis')).toBeVisible();
        await expect(page.getByTestId('nav-link-project-dashboard')).toBeVisible();
        await expect(page.getByTestId('nav-link-project-transactions')).toBeVisible();
        await expect(page.getByTestId('nav-link-project-members')).toBeVisible();
        await expect(page.getByTestId('nav-link-project-roles')).toBeVisible();
        await expect(page.getByText('Project dashboard')).toHaveCount(0);
        await expect(page.getByText('Project workspace')).toHaveCount(0);
    });

    test('project account quick action follows the selected language', async ({ page }) => {
        await loginAs(page, 'project.manager@example.test');
        await page.goto(projectPath('factoryA'));
        await setLanguage(page, 'vi');
        await page.getByTestId('quick-create-menu').click();
        await expect(page.getByTestId('quick-create-project-account')).toHaveText('Thêm tài khoản dự án');

        await setLanguage(page, 'en');
        await page.getByTestId('quick-create-menu').click();
        await expect(page.getByTestId('quick-create-project-account')).toHaveText('Add project account');
    });

    test('E2E-PROJ-006B - Sidebar Shows Active Project Workflow Shortcuts', async ({ page }) => {
        await loginAs(page, 'project.manager@example.test');
        await page.goto(projectPath('factoryA'));

        await page.getByTestId('scope-switcher-trigger').click();
        await expect(page.getByTestId('scope-switcher').locator(`a[href="${projectPath('factoryA')}"]`)).toBeVisible();
        await expect(page.getByTestId('nav-link-project-dashboard')).toBeVisible();
        await expect(page.getByTestId('nav-link-project-transactions')).toBeVisible();
        await expect(page.getByTestId('nav-link-project-accounts')).toBeVisible();
        await expect(page.getByTestId('nav-link-project-budgets')).toBeVisible();
        await expect(page.getByTestId('nav-link-project-goals')).toBeVisible();
        await expect(page.getByTestId('nav-link-project-categories')).toBeVisible();
        await expect(page.getByTestId('nav-link-project-members')).toBeVisible();
        await expect(page.getByTestId('nav-link-project-roles')).toBeVisible();
        await expect(page.getByTestId('nav-link-project-reports')).toBeVisible();
    });

    test('E2E-PROJ-006C - Project Switcher Has Clear Label And Usable Width', async ({ page }) => {
        await loginAs(page, 'admin@example.test');
        await page.goto(projectPath('factoryA'));

        await expect(page.getByTestId('scope-switcher-trigger')).toContainText('Factory A');
        await page.getByTestId('scope-switcher-trigger').click();
        await expect(page.getByTestId('scope-switcher').locator(`a[href="${projectPath('factoryB')}"]`)).toBeVisible();
    });

    test('E2E-PROJ-007 - Viewer Does Not See Project Management Tabs', async ({ page }) => {
        await loginAs(page, 'project.viewer@example.test');
        await page.goto(projectPath('factoryA'));

        await expect(page.getByTestId('nav-link-project-dashboard')).toBeVisible();
        await expect(page.getByTestId('nav-link-project-transactions')).toBeVisible();
        await expect(page.getByTestId('nav-link-project-members')).toHaveCount(0);
        await expect(page.getByTestId('nav-link-project-roles')).toHaveCount(0);

        await page.goto(`${projectPath('factoryA')}/transactions`);
        await expect(page.getByTestId('project-transaction-add-action')).toHaveCount(0);
    });

    test('E2E-PROJ-008 - Create Project Transaction With Project Category Only', async ({ page }) => {
        const name = uniqueName('E2E project-only transaction');
        await loginAs(page, 'project.manager@example.test');
        await createProjectTransaction(page, {
            name,
            amount: '1200.000',
            projectCategory: 'Construction / Materials',
        });

        await page.locator('#project-transaction-search').fill(name);
        await page.getByTestId('project-transaction-filter').click();
        const row = transactionRow(page, name);
        await expect(row).toBeVisible();
        await expect(row.getByTestId('project-transaction-project-category-cell')).toContainText('Construction / Materials');
        await expect(row.getByTestId('project-transaction-common-category-cell')).toHaveCount(0);
        await row.locator('[data-testid^="project-transaction-edit-"]').click();
        const form = page.getByTestId('project-transaction-form-modal');
        await form.locator('#project-transaction-name').fill(`${name} updated`);
        const updated = waitForAction(page, `${projectPath('factoryA')}/transactions/`, 'PUT');
        await form.getByTestId('modal-primary-action').click();
        await updated;
        await expect(form).toHaveCount(0);
        await expect(transactionRow(page, `${name} updated`)).toBeVisible();

        await loginAs(page, 'global_accountant@example.test');
        await page.goto(`/organizations/default-organization/transactions?search=${encodeURIComponent(name)}`);
        await expect(transactionRow(page, name)).toHaveCount(0);
    });

    test('E2E-PROJ-009 - Project Transaction Requires A Local Category', async ({ page }) => {
        const name = uniqueName('E2E common-only project transaction');
        await loginAs(page, 'project.manager@example.test');
        await page.goto(`${projectPath('factoryA')}/transactions`);
        await page.getByTestId('project-transaction-add-action').click();
        const form = page.getByTestId('project-transaction-form-modal');
        await selectAppOption(page, 'project-transaction-account-select', 'Factory A Cash');
        await expect(form.getByTestId('project-transaction-common-category-select')).toHaveCount(0);
        await form.locator('#project-transaction-name').fill(name);
        await form.locator('#project-transaction-amount').fill('800.000');
        await form.locator('#project-transaction-date').fill(today);
        const response = waitForAction(page, `/projects/${fixture.projects.factoryA.code}/transactions`, 'POST');
        await form.getByTestId('modal-primary-action').click();
        await response;
        await expect(form.getByText(/Vui lòng chọn hạng mục dự án\.|Please choose a project category\./i)).toBeVisible();
        await expect(transactionRow(page, name)).toHaveCount(0);
    });

    test('E2E-PROJ-010 - Reject Direct Organization Category On Project Transaction', async ({ page }) => {
        const name = uniqueName('E2E direct organization category');
        await loginAs(page, 'project.manager@example.test');
        await page.goto(`${projectPath('factoryA')}/transactions`);
        const response = await csrfRequest(page, 'POST', `${projectPath('factoryA')}/transactions`, {
            headers: { Accept: 'application/json' },
            data: projectTransactionPayload({ name, global_sub_category_id: String(fixture.categories.commonLabor.id),
                sub_category_id: String(fixture.categories.projectLabor.id) }),
        });
        expect(response.status()).toBe(422);
        expect((await response.json()).errors).toHaveProperty('global_sub_category_id');
        await expect(transactionRow(page, name)).toHaveCount(0);
    });

    test('E2E-PROJ-011 - Project Transaction Requires At Least One Category', async ({ page }) => {
        const name = uniqueName('E2E missing category transaction');
        await loginAs(page, 'project.manager@example.test');
        await page.goto(`${projectPath('factoryA')}/transactions`);
        await page.getByTestId('project-transaction-add-action').click();

        const form = page.getByTestId('project-transaction-form-modal');
        await selectAppOption(page, 'project-transaction-account-select', 'Factory A Cash');
        await form.locator('#project-transaction-name').fill(name);
        await form.locator('#project-transaction-amount').fill('99.000');
        await form.locator('#project-transaction-date').fill(today);
        await form.getByTestId('modal-primary-action').click();

        await expect(form).toBeVisible();
        await expect(form.locator('.invalid-feedback')).toContainText(/category|hạng mục|phân loại/i);
        await page.keyboard.press('Escape');
        await page.goto(`${projectPath('factoryA')}/transactions`);
        await expect(transactionRow(page, name)).toHaveCount(0);
    });

    test('E2E-PROJ-012 - Project Category Selector Excludes Other Project Categories', async ({ page }) => {
        await loginAs(page, 'project.manager@example.test');
        await page.goto(`${projectPath('factoryA')}/transactions`);
        await page.getByTestId('project-transaction-add-action').click();
        await page.getByTestId('project-transaction-project-category-select').click();

        const options = page.locator('.multiselect-dropdown:not(.is-hidden) .multiselect-option');
        await expect(options.filter({ hasText: 'Construction / Materials' })).toBeVisible();
        await expect(options.filter({ hasText: 'Marketing / Ads' })).toHaveCount(0);
        await expect(options.filter({ hasText: 'Expense / Materials' })).toHaveCount(0);
    });

    test('E2E-PROJ-013 - Project Form Does Not Offer Organization Categories', async ({ page }) => {
        await loginAs(page, 'project.manager@example.test');
        await page.goto(`${projectPath('factoryA')}/transactions`);
        await page.getByTestId('project-transaction-add-action').click();
        await expect(page.getByTestId('project-transaction-common-category-select')).toHaveCount(0);
        await expect(page.getByTestId('project-transaction-project-category-select')).toBeVisible();
    });

    test('E2E-PROJ-014 - Project Dashboard Shows Local Category Breakdown', async ({ page }) => {
        await loginAs(page, 'project.manager@example.test');
        await setLanguage(page, 'vi');
        await page.goto(projectPath('factoryA'));

        await expect(page.getByTestId('project-dashboard-project-category-breakdown')).toContainText('Labor');
        const dashboard = JSON.parse(await page.locator('script[data-page="app"]').textContent()).props;
        const labor = dashboard.project_category_breakdown.find((row) => row.label.includes('Labor') && row.currency === 'VND');
        expect(Number(labor?.amount)).toBeGreaterThan(0);
        const displayedAmount = Number(labor.amount).toLocaleString('vi-VN', { minimumFractionDigits: 0, maximumFractionDigits: 3 });
        await expect(page.getByTestId('project-dashboard-project-category-breakdown')).toContainText(displayedAmount);
        await expect(page.getByTestId('project-dashboard-common-category-breakdown')).toHaveCount(0);
        await page.goto(`${projectPath('factoryA')}/reports`);
        await expect(page.getByText(/Phân tích Hạng mục dự án|Project category breakdown/i).first()).toBeVisible();
        await expect(page.getByText(/Phân tích Hạng mục chung|Common category breakdown/i)).toHaveCount(0);
    });

    test('E2E-PROJ-015 - Common Category Report Includes Project Records By Default', async ({ page }) => {
        await loginAs(page, 'project.manager@example.test');
        await page.goto('/organizations/default-organization/reports/categories');

        await expect(page.getByTestId('common-category-report-scope-select')).toBeVisible();
        await expect(page.getByText('FACTORY-A').first()).toBeVisible();
        // The fixture has no Project → Organization category mapping: its facts
        // must remain in the total under the explicit unmapped bucket.
        await expect(page.getByRole('row').filter({ hasText: 'FACTORY-A' })).toContainText(/chưa ánh xạ|unmapped/i);
        await expect(page.getByText('FACTORY-B')).toHaveCount(0);
    });

    test('E2E-PROJ-016 - Common Category Report Excludes Project Records In Global-Only Mode', async ({ page }) => {
        await loginAs(page, 'project.manager@example.test');
        await page.goto('/organizations/default-organization/reports/categories');
        await selectAppOption(page, 'common-category-report-scope-select', /Chỉ bản ghi chung|Global records only/i);

        await expect(page.getByText('FACTORY-A')).toHaveCount(0);
        await expect(page).toHaveURL(/scope=global_only/);
    });

    test('E2E-PROJ-017 - Viewer Cannot Create Project Transaction By Direct UI', async ({ page }) => {
        await loginAs(page, 'project.viewer@example.test');
        await page.goto(`${projectPath('factoryA')}/transactions`);

        await expect(page.getByTestId('project-transaction-add-action')).toHaveCount(0);
        await expect(page.locator('[data-testid^="project-transaction-edit-"]')).toHaveCount(0);
        await expect(page.locator('[data-testid^="project-transaction-delete-"]')).toHaveCount(0);
    });

    test('E2E-PROJ-018 - Viewer Direct POST Is Rejected', async ({ page }) => {
        await loginAs(page, 'project.viewer@example.test');
        await page.goto(`${projectPath('factoryA')}/transactions`);
        const response = await csrfRequest(page, 'POST', `${projectPath('factoryA')}/transactions`, {
            form: projectTransactionPayload({ name: uniqueName('Forbidden viewer create') }),
        });

        expect(response.status()).toBe(403);
    });

    test('E2E-PROJ-019 - Manager Of Project B Cannot Access Project A', async ({ page }) => {
        await loginAs(page, 'project.b.manager@example.test');
        const response = await page.goto(projectPath('factoryA'), { waitUntil: 'domcontentloaded' });

        expect([403, 404]).toContain(response.status());
        await expect(page.getByText('Factory A')).toHaveCount(0);
    });

    test('E2E-PROJ-020 - Project Member Management', async ({ page }) => {
        await loginAs(page, 'project.manager@example.test');
        await page.goto(`${projectPath('factoryA')}/members`);

        await expect(page.getByTestId('project-member-table')).toContainText('project.viewer@example.test');
        await page.getByTestId('project-member-add-action').click();
        const form = page.getByTestId('project-member-form-modal');
        await form.locator('#project-member-email').fill('outsider@example.test');
        await selectAppOption(page, 'project-member-role-select', 'E2E Factory A Viewer');
        const response = waitForAction(page, `${projectPath('factoryA')}/members`, 'POST');
        await form.getByTestId('modal-primary-action').click();
        await response;
        await expect(page.getByTestId('project-invitation-table')).toContainText('outsider@example.test');
        await expect(page.getByTestId('project-member-table')).not.toContainText('outsider@example.test');

        await loginAs(page, 'outsider@example.test');
        const denied = await page.goto(projectPath('factoryA'));
        expect([403, 404]).toContain(denied.status());
    });

    test('E2E-PROJ-021 - Project Role Category Scope UI', async ({ page }) => {
        await loginAs(page, 'project.manager@example.test');
        await page.goto(`${projectPath('factoryA')}/roles`);
        await page.getByTestId(`project-role-edit-${fixture.roles.viewerA.id}`).click();

        const form = page.getByTestId('project-role-form-modal');
        await expect(form.getByTestId('permission-matrix')).toBeVisible();
        await expect(form.getByTestId('category-scope-tree')).toContainText('Construction');
        await expect(form.getByTestId('category-scope-tree')).not.toContainText('Expense');
        await expect(form.getByTestId('category-scope-tree')).not.toContainText('Marketing');
        await expect(form.getByTestId(`scope-sub-category-${fixture.categories.projectLabor.id}`)).toBeChecked();
        await expect(form.getByTestId(`scope-sub-category-${fixture.categories.commonLabor.id}`)).toHaveCount(0);
    });

    test('E2E-PROJ-022 - Global Transaction Regression', async ({ page }) => {
        const name = uniqueName('E2E global transaction');
        await loginAs(page, 'global_accountant@example.test');
        await page.goto('/organizations/default-organization/transactions');
        const response = await csrfRequest(page, 'POST', '/organizations/default-organization/transactions', {
            form: {
                account_id: String(fixture.accounts.mainWallet.id),
                sub_category_id: String(fixture.categories.commonOffice.id),
                type: 'expense',
                name,
                amount: '333.000',
                transaction_date: today,
                due_date: '',
                reference: `E2E-GLOBAL-${Date.now()}`,
                description: '',
            },
        });
        expect(response.status()).toBe(302);

        await page.goto(`/organizations/default-organization/transactions?search=${encodeURIComponent(name)}`);
        await expect(transactionRow(page, name)).toBeVisible();
        await expect(page.getByTestId('project-transaction-table')).toHaveCount(0);
        await expect(transactionRow(page, 'E2E Factory A contractor')).toHaveCount(0);
    });

    test('E2E-PROJ-023 - Project Export Includes Local Category Only', async ({ page }) => {
        await loginAs(page, 'project.manager@example.test');
        await page.goto(`${projectPath('factoryA')}/transactions`);
        const response = await page.request.get(`${projectPath('factoryA')}/transactions/export`);

        expect(response.status()).toBe(200);
        const csv = await response.text();
        expect(csv).toContain('project_code');
        expect(csv).not.toContain('common_category');
        expect(csv).toContain('project_category');
        expect(csv).toContain('FACTORY-A');
        expect(csv).toContain('E2E Factory A contractor');
        expect(csv).not.toContain('E2E Factory B ad spend');
    });

    test('E2E-PROJ-024 - Project Switcher Changes Context', async ({ page }) => {
        await loginAs(page, 'admin@example.test');
        await page.goto(projectPath('factoryA'));
        await page.getByTestId('scope-switcher-trigger').click();
        await page.getByTestId('scope-switcher').locator(`a[href="${projectPath('factoryB')}"]`).click();

        await expect(page).toHaveURL(new RegExp(`/projects/${fixture.projects.factoryB.code}$`));
        await expect(page.getByTestId('scope-switcher-trigger')).toContainText('Factory B');
        await page.goto(`${projectPath('factoryB')}/transactions`);
        await expect(transactionRow(page, 'E2E Factory A contractor')).toHaveCount(0);
    });

    test('E2E-PROJ-025 - Project Rejects Accounts From Another Scope', async ({ page }) => {
        await loginAs(page, 'project.no-global-account@example.test');
        await page.goto(`${projectPath('factoryA')}/transactions`);
        await page.getByTestId('project-transaction-add-action').click();
        await page.getByTestId('project-transaction-account-select').click();
        await expect(page.locator('.multiselect-dropdown:not(.is-hidden) .multiselect-option').filter({ hasText: 'Main Wallet' })).toHaveCount(0);
        await expect(page.locator('.multiselect-dropdown:not(.is-hidden) .multiselect-option').filter({ hasText: 'Factory A Cash' })).toBeVisible();

        await loginAs(page, 'project.manager@example.test');
        await page.goto(`${projectPath('factoryA')}/transactions`);
        await page.getByTestId('project-transaction-add-action').click();
        await page.getByTestId('project-transaction-account-select').click();
        await expect(page.locator('.multiselect-dropdown:not(.is-hidden) .multiselect-option').filter({ hasText: 'Main Wallet' })).toHaveCount(0);
        await expect(page.locator('.multiselect-dropdown:not(.is-hidden) .multiselect-option').filter({ hasText: 'Factory A Cash' })).toBeVisible();
        await page.goto(`${projectPath('factoryA')}/accounts`);
        const row = page.getByTestId(`project-account-row-${fixture.accounts.mainWallet.id}`);
        await expect(row).toHaveCount(0);
        const invalidGoal = await csrfRequest(page, 'POST', `${projectPath('factoryA')}/goals`, {
            headers: { Accept: 'application/json' },
            form: { account_id: String(fixture.accounts.mainWallet.id), name: uniqueName('Invalid cross-scope goal'),
                opening_amount: '0', target_amount: '1000', deposit_amount: '0', status: 'active' },
        });
        expect(invalidGoal.status()).toBe(422);
    });

    test('E2E-PROJ-026 - Project Viewer Uses Local Category Grants', async ({ page }) => {
        await loginAs(page, 'project.viewer@example.test');
        await page.goto(`${projectPath('factoryA')}/transactions`);

        await expect(transactionRow(page, 'E2E Factory A contractor')).toBeVisible();
        await expect(page.getByTestId('project-transaction-add-action')).toHaveCount(0);
        await page.goto(projectPath('factoryA'));
        await expect(page.getByTestId('project-dashboard-project-category-breakdown')).toContainText('Labor');
    });

    test('E2E-PROJ-027 - Cross-Project Report Requires Project Report Permission', async ({ page }) => {
        await loginAs(page, 'project.manager@example.test');
        await page.goto('/organizations/default-organization/reports/categories');

        await expect(page.getByText('FACTORY-A').first()).toBeVisible();
        await expect(page.getByText('FACTORY-B')).toHaveCount(0);
        await expect(page.getByText('Marketing')).toHaveCount(0);
    });

    test('E2E-PROJ-028 - Project Category CRUD Stays In Project Scope', async ({ page }) => {
        const categoryName = uniqueName('E2E Project Category');
        const subName = uniqueName('E2E Project Sub');
        const renamedSubName = `${subName} Renamed`;

        await loginAs(page, 'project.manager@example.test');
        await page.goto(`${projectPath('factoryA')}/categories`);
        await page.getByTestId('project-category-add-action').click();
        let form = page.getByTestId('project-category-form-modal');
        await form.locator('#project-category-name').fill(categoryName);
        let response = waitForAction(page, `${projectPath('factoryA')}/categories`, 'POST');
        await form.getByTestId('modal-primary-action').click();
        await response;
        await expect(page.getByText(categoryName)).toBeVisible();

        await page.getByTestId('project-sub-category-add-action').click();
        form = page.getByTestId('project-sub-category-form-modal');
        await selectAppOption(page, 'project-sub-category-parent-select', categoryName);
        await form.locator('#project-sub-category-name').fill(subName);
        response = waitForAction(page, `${projectPath('factoryA')}/sub-categories`, 'POST');
        await form.getByTestId('modal-primary-action').click();
        await response;
        await expect(page.getByText(subName)).toBeVisible();

        const subNode = page.locator('[data-testid^="sub-category-node-"]').filter({ hasText: subName }).first();
        await subNode.getByRole('button', { name: /Sửa|Edit/i }).click();
        form = page.getByTestId('project-sub-category-form-modal');
        await form.locator('#project-sub-category-name').fill(renamedSubName);
        response = waitForAction(page, `${projectPath('factoryA')}/sub-categories/`, 'PUT');
        await form.getByTestId('modal-primary-action').click();
        await response;
        await expect(page.getByText(renamedSubName)).toBeVisible();

        const invalid = await csrfRequest(page, 'POST', `${projectPath('factoryA')}/sub-categories`, {
            form: {
                category_id: String(fixture.categories.projectBCategory.id),
                parent_id: '',
                name: uniqueName('Invalid cross scope sub'),
                description: '',
                color: '#2563eb',
                icon: '',
                is_active: '1',
            },
        });
        expect(invalid.status()).toBe(302);

        await page.goto(`${projectPath('factoryB')}/categories`);
        await expect(page.getByText(categoryName)).toHaveCount(0);
        await expect(page.getByText(renamedSubName)).toHaveCount(0);
    });

    test('E2E-PROJ-029 - Project Account CRUD And Activity Isolation', async ({ page }) => {
        const accountName = uniqueName('E2E Factory A Account');
        const renamed = `${accountName} Renamed`;
        const transactionName = uniqueName('E2E account activity');

        await loginAs(page, 'project.manager@example.test');
        await page.goto(`${projectPath('factoryA')}/accounts`);
        await page.getByTestId('project-account-add-action').click();
        let form = page.getByTestId('project-account-form-modal');
        await form.locator('#project-account-name').fill(accountName);
        await form.locator('#project-account-opening-balance').fill('1000.000');
        let response = waitForAction(page, `${projectPath('factoryA')}/accounts`, 'POST');
        await form.getByTestId('modal-primary-action').click();
        await response;
        await expect(page.getByText(accountName)).toBeVisible();

        let accountRow = page.locator('[data-testid^="project-account-row-"]').filter({ hasText: accountName }).first();
        await accountRow.getByRole('button', { name: /Sửa|Edit/i }).click();
        form = page.getByTestId('project-account-form-modal');
        await form.locator('#project-account-name').fill(renamed);
        response = waitForAction(page, `${projectPath('factoryA')}/accounts/`, 'PUT');
        await form.getByTestId('modal-primary-action').click();
        await response;
        await expect(page.getByText(renamed)).toBeVisible();

        await createProjectTransaction(page, {
            name: transactionName,
            accountName: renamed,
            projectCategory: 'Construction / Materials',
            amount: '250.000',
        });
        await page.goto(`${projectPath('factoryB')}/accounts`);
        await expect(page.getByText(renamed)).toHaveCount(0);
        await loginAs(page, 'admin@example.test');
        await page.goto('/organizations/default-organization/accounts');
        await expect(page.getByText(renamed)).toHaveCount(0);

        await loginAs(page, 'project.manager@example.test');
        await page.goto(`${projectPath('factoryA')}/accounts`);
        accountRow = page.locator('[data-testid^="project-account-row-"]').filter({ hasText: renamed }).first();
        await expect(accountRow.locator('td').nth(5)).toHaveText(/\s*750\s*VND\s*/);
        const crossProject = await csrfRequest(page, 'PUT', `${projectPath('factoryA')}/accounts/${fixture.accounts.factoryBCash.id}`, {
            form: {
                name: 'Invalid cross project account update',
                account_number: 'INVALID',
                opening_balance: '1.000',
                description: '',
                type: 'cash',
                currency: 'VND',
                is_active: '1',
            },
        });
        expect(crossProject.status()).toBe(404);
    });

    test('E2E-PROJ-030 - Project Budget Uses Local Category', async ({ page }) => {
        const slot = Date.now() % 600;
        const year = 2032 + Math.floor(slot / 12);
        const month = String(1 + slot % 12).padStart(2, '0');
        const period = `${year}-${month}-01`;
        const expenseDate = `${year}-${month}-15`;
        await loginAs(page, 'project.manager@example.test');
        await page.goto(`${projectPath('factoryA')}/transactions`);
        const expense = await csrfRequest(page, 'POST', `${projectPath('factoryA')}/transactions`, {
            form: projectTransactionPayload({
                name: uniqueName('E2E local budget expense'),
                sub_category_id: String(fixture.categories.projectLabor.id),
                amount: '321', transaction_date: expenseDate,
            }),
        });
        expect(expense.status()).toBe(302);
        await page.goto(`${projectPath('factoryA')}/budgets`);
        await page.getByTestId('project-budget-add-action').click();
        const form = page.getByTestId('project-budget-form-modal');
        await expect(form.getByTestId('project-budget-common-category-select')).toHaveCount(0);
        await selectAppOption(page, 'project-budget-project-category-select', 'Construction / Labor');
        await form.locator('#project-budget-period').fill(period);
        await form.locator('#project-budget-amount').fill('5000.000');
        const response = waitForAction(page, `${projectPath('factoryA')}/budgets`, 'POST');
        await form.getByTestId('modal-primary-action').click();
        await response;
        await expect(page.getByText('Construction / Labor').first()).toBeVisible();
        const budgetRow = page.locator('[data-testid^="project-budget-row-"]')
            .filter({ hasText: 'Construction / Labor' }).filter({ hasText: period })
            .first();
        await expect(budgetRow).toContainText(/321\s*VND/);

        const duplicate = await csrfRequest(page, 'POST', `${projectPath('factoryA')}/budgets`, {
            form: {
                sub_category_id: String(fixture.categories.projectLabor.id),
                period_start: period,
                amount: '6000.000',
                is_active: '1',
            },
        });
        expect(duplicate.status()).toBe(302);
        await page.goto(`${projectPath('factoryA')}/budgets`);
        const samePeriod = page.locator('[data-testid^="project-budget-row-"]')
            .filter({ hasText: 'Construction / Labor' }).filter({ hasText: period });
        await expect(samePeriod).toHaveCount(1);
        await expect(samePeriod).toContainText(/5[.,]000\s*VND/);
    });

    test('E2E-PROJ-031 - Project Goal Account Ownership', async ({ page }) => {
        const goalName = uniqueName('E2E Factory A Goal');
        const renamed = `${goalName} Renamed`;

        await loginAs(page, 'project.manager@example.test');
        await page.goto(`${projectPath('factoryA')}/goals`);
        await page.getByTestId('project-goal-add-action').click();
        let form = page.getByTestId('project-goal-form-modal');
        await form.locator('#project-goal-name').fill(goalName);
        await selectAppOption(page, 'project-goal-account-select', 'Factory A Cash');
        await form.locator('#project-goal-opening').fill('100.000');
        await form.locator('#project-goal-target').fill('1000.000');
        await form.locator('#project-goal-date').fill('2026-12-31');
        let response = waitForAction(page, `${projectPath('factoryA')}/goals`, 'POST');
        await form.getByTestId('modal-primary-action').click();
        await response;
        await expect(page.getByText(goalName)).toBeVisible();

        const goalRow = page.locator('[data-testid^="project-goal-row-"]').filter({ hasText: goalName }).first();
        const goalEdit = goalRow.locator('[data-testid^="project-goal-edit-"]').first();
        const goalId = (await goalEdit.getAttribute('data-testid')).replace('project-goal-edit-', '');
        await goalEdit.click();
        form = page.getByTestId('project-goal-form-modal');
        await form.locator('#project-goal-name').fill(renamed);
        response = waitForAction(page, `${projectPath('factoryA')}/goals/${goalId}`, 'PUT');
        await form.getByTestId('modal-primary-action').click();
        await response;
        await expect(page.getByText(renamed)).toBeVisible();

        const invalid = await csrfRequest(page, 'PUT', `${projectPath('factoryA')}/goals/${goalId}`, {
            form: {
                account_id: String(fixture.accounts.factoryBCash.id),
                name: renamed,
                opening_amount: '100.000',
                target_amount: '1000.000',
                deposit_amount: '0.000',
                target_date: '2026-12-31',
                status: 'active',
                description: '',
            },
        });
        expect(invalid.status()).toBe(302);
        await page.goto(`${projectPath('factoryB')}/goals`);
        await expect(page.getByText(renamed)).toHaveCount(0);
        await loginAs(page, 'admin@example.test');
        await page.goto('/goals');
        await expect(page.getByText(renamed)).toHaveCount(0);
    });

    test('E2E-PROJ-032 - Project CSV previews invalid rows and commits a valid batch once', async ({ page }) => {
        await loginAs(page, 'project.manager@example.test');
        await page.goto(`${projectPath('factoryA')}/transactions`);
        const suffix = uniqueName('CSV');
        const invalidName = `${suffix} invalid`;
        const validName = `${suffix} valid`;
        const endpoint = `${projectPath('factoryA')}/transactions/import`;
        const preview = async (rows) => {
            const result = await csrfRequest(page, 'POST', `${endpoint}/preview`, {
                headers: { Accept: 'application/json' },
                multipart: { csvfile: { name: 'project-import.csv', mimeType: 'text/csv', buffer: Buffer.from(projectImportCsv(rows)) } },
            });
            expect(result.status()).toBe(201);
            return result.json();
        };
        const account = fixture.accounts.factoryACash.id;
        const local = fixture.categories.projectMaterials.id;
        const invalid = await preview([
            [account, local, 'expense', validName, '101.000', today, '', '', ''],
            [account, '', 'expense', invalidName, '202.000', today, '', '', ''],
        ]);
        expect(invalid.status).toBe('invalid');
        expect(invalid.errors).toEqual(expect.arrayContaining([expect.objectContaining({ line: 3, field: 'sub_category_id' })]));
        const rejected = await csrfRequest(page, 'POST', `${endpoint}/${invalid.id}/commit`, {
            headers: { Accept: 'application/json' }, data: { digest: invalid.digest },
        });
        expect(rejected.status()).toBe(422);
        await page.goto(`${projectPath('factoryA')}/transactions`);
        await expect(transactionRow(page, validName)).toHaveCount(0);
        await expect(transactionRow(page, invalidName)).toHaveCount(0);
        const ready = await preview([[account, local, 'expense', validName, '101.000', today, '', '', '']]);
        expect(ready.status).toBe('ready');
        const commit = await csrfRequest(page, 'POST', `${endpoint}/${ready.id}/commit`, {
            headers: { Accept: 'application/json' }, data: { digest: ready.digest },
        });
        expect(commit.status()).toBe(200);
        const committed = await commit.json();
        expect(committed.status).toBe('committed');
        expect(committed.transaction_ids).toHaveLength(1);
        const replay = await csrfRequest(page, 'POST', `${endpoint}/${ready.id}/commit`, {
            headers: { Accept: 'application/json' }, data: { digest: ready.digest },
        });
        expect(replay.status()).toBe(200);
        expect((await replay.json()).transaction_ids).toEqual(committed.transaction_ids);
        await page.goto(`${projectPath('factoryA')}/transactions`);
        await page.locator('#project-transaction-search').fill(validName);
        await page.getByTestId('project-transaction-filter').click();
        await expect(transactionRow(page, validName)).toHaveCount(1);
    });

    test('E2E-PROJ-033 - Project Receipt Lifecycle Authorization', async ({ page }) => {
        const name = process.env.E2E_DELETE_FIXTURE_SUFFIX
            ? `E2E receipt transaction ${process.env.E2E_DELETE_FIXTURE_SUFFIX}`
            : uniqueName('E2E receipt transaction');
        await loginAs(page, 'project.manager@example.test');
        await page.goto(`${projectPath('factoryA')}/transactions`);
        const create = await csrfRequest(page, 'POST', `${projectPath('factoryA')}/transactions`, {
            multipart: {
                ...projectTransactionPayload({
                    name,
                    sub_category_id: String(fixture.categories.projectMaterials.id),
                }),
                receipt: {
                    name: 'receipt.png',
                    mimeType: 'image/png',
                    buffer: pngBuffer(),
                },
            },
        });
        expect(create.status()).toBe(302);
        await page.goto(`${projectPath('factoryA')}/transactions?search=${encodeURIComponent(name)}`);
        const receiptLink = transactionRow(page, name).locator('a[data-testid^="project-transaction-receipt-"]').first();
        await expect(receiptLink).toHaveAttribute('href', /receipt/);
        const receiptHref = await receiptLink.getAttribute('href');
        const transactionId = receiptHref.match(/transactions\/(\d+)\/receipt/)[1];
        const receipt = await page.request.get(receiptHref);
        expect(receipt.status()).toBe(200);

        const deleteReceipt = await csrfRequest(page, 'DELETE', `${projectPath('factoryA')}/transactions/${transactionId}/receipt`);
        expect(deleteReceipt.status()).toBe(302);
        const deletedReceipt = await page.request.get(receiptHref);
        expect(deletedReceipt.status()).toBe(404);

        await loginAs(page, 'outsider@example.test');
        const outsiderReceipt = await page.request.get(receiptHref);
        expect([403, 404]).toContain(outsiderReceipt.status());
    });

    test('E2E-PROJ-034 - Pay Upcoming Project Transaction Exactly Once', async ({ page }) => {
        const name = uniqueName('E2E upcoming project payment');
        await loginAs(page, 'project.manager@example.test');
        await page.goto(`${projectPath('factoryA')}/transactions`);
        const create = await csrfRequest(page, 'POST', `${projectPath('factoryA')}/transactions`, {
            form: projectTransactionPayload({
                name, sub_category_id: String(fixture.categories.projectMaterials.id),
                type: 'upcoming_expense', due_date: today,
            }),
        });
        expect(create.status()).toBe(302);
        await page.goto(`${projectPath('factoryA')}/transactions`);
        await page.locator('#project-transaction-search').fill(name);
        await page.getByTestId('project-transaction-filter').click();
        const row = transactionRow(page, name);
        await expect(row).toBeVisible();
        const transactionId = (await row.getAttribute('data-testid')).match(/\d+$/)[0];
        const payResponse = page.waitForResponse(
            (response) => response.url().includes(`${projectPath('factoryA')}/transactions/${transactionId}/pay`)
                && response.request().method() === 'POST',
        );
        await page.getByTestId(`project-transaction-pay-${transactionId}`).click();
        await page.getByTestId('schedule-payment-dialog').getByTestId('schedule-payment-date').fill('2026-12-06');
        await page.getByTestId('schedule-payment-dialog').getByTestId('modal-primary-action').click();
        await payResponse;
        await expect(transactionRow(page, name)).toContainText(/Đã ghi sổ|Settled/i);
        await expect(transactionRow(page, name)).toContainText('2026-12-06');

        const retry = await csrfRequest(page, 'POST', `${projectPath('factoryA')}/transactions/${transactionId}/pay`);
        expect(retry.status()).toBe(302);
        await page.goto(`${projectPath('factoryA')}/transactions?search=${encodeURIComponent(name)}`);
        await expect(transactionRow(page, name)).toContainText(/Đã ghi sổ|Settled/i);

        const wrongProject = await csrfRequest(page, 'POST', `${projectPath('factoryA')}/transactions/${fixture.transactions.factoryB.id}/pay`);
        expect(wrongProject.status()).toBe(404);

        await loginAs(page, 'project.viewer@example.test');
        await page.goto(`${projectPath('factoryA')}/transactions`);
        const forbidden = await csrfRequest(page, 'POST', `${projectPath('factoryA')}/transactions/${transactionId}/pay`);
        expect(forbidden.status()).toBe(403);
    });

    test('W03 - voided project transaction stays visible without editing actions', async ({ page }) => {
        await loginAs(page, 'project.manager@example.test');
        await page.goto(`${projectPath('factoryA')}/transactions?search=${encodeURIComponent('E2E Factory A project material')}`);
        const row = transactionRow(page, 'E2E Factory A project material');
        await expect(row).toBeVisible();
        await row.locator('[data-testid^="project-transaction-delete-"]').click();
        await page.getByTestId('confirm-dialog-confirm').click();
        await expect(row).toContainText(/Đã hủy|Voided/i);
        await expect(row.locator('[data-testid^="project-transaction-delete-"]')).toHaveCount(0);
        await expect(row.locator('[data-testid^="project-transaction-edit-"]')).toHaveCount(0);
        await page.reload();
        await expect(row).toContainText(/Đã hủy|Voided/i);
    });

    test('E2E-PROJ-035 - Project Update Archive And Delete Guard', async ({ page }) => {
        await loginAs(page, 'admin@example.test');
        await page.goto('/projects');
        const update = await csrfRequest(page, 'PATCH', `/projects/${fixture.projects.factoryA.code}`, {
            form: {
                name: 'Factory A Updated',
                code: 'FACTORY-A',
                description: 'Factory A archived guard check',
                status: 'paused',
                color: '#2563eb',
                starts_at: '2026-07-01',
                ends_at: '2026-12-31',
                is_active: '1',
            },
        });
        expect(update.status()).toBe(302);
        await page.goto('/projects');
        await expect(page.getByTestId('project-table').getByRole('link', { name: 'Factory A Updated' })).toBeVisible();

        await loginAs(page, 'project.viewer@example.test');
        await page.goto('/dashboard');
        const viewerUpdate = await csrfRequest(page, 'PATCH', `/projects/${fixture.projects.factoryA.code}`, {
            form: {
                name: 'Viewer Should Not Update',
                code: 'FACTORY-A',
                status: 'active',
                color: '#2563eb',
                starts_at: '2026-07-01',
                ends_at: '2026-12-31',
                is_active: '1',
            },
        });
        expect(viewerUpdate.status()).toBe(403);

        await loginAs(page, 'admin@example.test');
        await page.goto('/projects');
        const deleteResponse = await csrfRequest(page, 'DELETE', `/projects/${fixture.projects.factoryA.code}`);
        expect(deleteResponse.status()).toBe(302);
        await page.goto('/projects');
        await expect(page.getByTestId('project-table').getByRole('link', { name: 'Factory A Updated' })).toBeVisible();
        await page.goto(`${projectPath('factoryA')}/transactions`);
        await expect(transactionRow(page, 'E2E Factory A contractor')).toBeVisible();
    });

    function projectPath(key) {
        return `/projects/${fixture.projects[key].code}`;
    }
});

function loadFixture() {
    const fixtureFile = process.env.E2E_PROJECT_FIXTURE_FILE;
    if (!fixtureFile || !path.isAbsolute(fixtureFile)) throw new Error('Set E2E_PROJECT_FIXTURE_FILE to the prepared fixture for the target database.');
    return JSON.parse(readFileSync(fixtureFile, 'utf8'));
}

async function waitForAction(page, urlPart, method) {
    const response = await page.waitForResponse(
        (candidate) => candidate.url().includes(urlPart) && candidate.request().method() === method,
        { timeout: 60000 },
    );
    expect(response.status()).toBeLessThan(400);

    return response;
}

async function createProjectTransaction(page, overrides = {}) {
    await page.goto(`/projects/${fixture.projects.factoryA.code}/transactions`);
    await page.getByTestId('project-transaction-add-action').click();
    const form = page.getByTestId('project-transaction-form-modal');
    await selectAppOption(page, 'project-transaction-account-select', overrides.accountName || 'Factory A Cash');

    if (overrides.projectCategory) {
        await selectAppOption(page, 'project-transaction-project-category-select', overrides.projectCategory);
    }

    if (overrides.type) {
        await selectAppOption(page, 'project-transaction-type-select', overrides.type);
    }

    await form.locator('#project-transaction-name').fill(overrides.name);
    await form.locator('#project-transaction-amount').fill(overrides.amount || '100.000');
    await form.locator('#project-transaction-date').fill(today);
    const response = waitForAction(page, `/projects/${fixture.projects.factoryA.code}/transactions`, 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
    await expect(form).toHaveCount(0, { timeout: 60000 });
}

function transactionRow(page, name) {
    return page.locator('tbody tr').filter({ hasText: name }).first();
}

async function expectSelectUsable(page, testId, minWidth) {
    const select = page.getByTestId(testId);
    const box = await select.boundingBox();
    expect(box).not.toBeNull();
    expect(box.width).toBeGreaterThanOrEqual(minWidth);

    await select.click();
    const dropdown = page.locator('.multiselect-dropdown:not(.is-hidden)').first();
    await expect(dropdown).toBeVisible();
    const dropdownBox = await dropdown.boundingBox();
    expect(dropdownBox).not.toBeNull();
    expect(dropdownBox.width).toBeGreaterThanOrEqual(minWidth);
    await page.keyboard.press('Escape');
}

async function expectToolbarControlCentersAligned(page, firstTestId, secondTestId) {
    const first = await page.getByTestId(firstTestId).boundingBox();
    const second = await page.getByTestId(secondTestId).boundingBox();
    expect(first).not.toBeNull();
    expect(second).not.toBeNull();

    const firstCenter = first.y + (first.height / 2);
    const secondCenter = second.y + (second.height / 2);
    expect(Math.abs(firstCenter - secondCenter)).toBeLessThanOrEqual(8);
}

function uniqueName(prefix) {
    return `${prefix} ${Date.now()} ${Math.floor(Math.random() * 1000)}`;
}

function projectTransactionPayload(overrides = {}) {
    return {
        account_id: String(fixture.accounts.factoryACash.id),
        sub_category_id: '',
        type: 'expense',
        name: uniqueName('E2E direct project transaction'),
        amount: '100.000',
        transaction_date: today,
        due_date: '',
        reference: '',
        description: '',
        ...overrides,
    };
}

function projectImportCsv(rows) {
    const headers = [
        'account_id',
        'sub_category_id',
        'type',
        'name',
        'amount',
        'transaction_date',
        'due_date',
        'reference',
        'description',
    ];

    return [headers, ...rows]
        .map((row) => row.map((value) => `"${String(value ?? '').replaceAll('"', '""')}"`).join(','))
        .join('\n');
}

function pngBuffer() {
    return Buffer.from(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p9sAAAAASUVORK5CYII=',
        'base64',
    );
}
