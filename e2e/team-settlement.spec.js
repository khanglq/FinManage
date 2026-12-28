import { expect, test } from '@playwright/test';
import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { openRegisteredTeamInvitation, loginAs, selectAppOption } from './support.js';

const laravelLog = process.env.E2E_LARAVEL_LOG;
if (!laravelLog || !path.isAbsolute(laravelLog)) {
    throw new Error('Set E2E_LARAVEL_LOG to the prepared target application log.');
}

test.use({ actionTimeout: 15000 });

test.describe.serial('team settlement cycle', () => {
    test.setTimeout(480000);

    test('E2E-SETTLEMENT-001 - Member Pays Partial And Remaining Settlement Across Team And Personal Scopes', async ({ page }) => {
        const suffix = uniqueSuffix();
        const teamName = `E2E Settlement Team ${suffix}`;
        const teamAccount = `Team Wallet ${suffix}`;
        const expenseCategory = `Team Activity ${suffix}`;
        const expenseSubCategory = `Court ${suffix}`;
        const incomeCategory = `Team Contributions ${suffix}`;
        const incomeSubCategory = `Member Settlement ${suffix}`;
        const transactionName = `Team Event ${suffix}`;
        const personalAccount = `Personal Wallet ${suffix}`;
        const personalCategory = `Team Expense ${suffix}`;
        const personalSubCategory = `Settlement Payment ${suffix}`;
        const reclassifiedCategory = `Sports ${suffix}`;
        const reclassifiedSubCategory = `Badminton ${suffix}`;

        await loginAs(page, 'admin@example.test');
        const teamId = await createTeam(page, teamName);
        await inviteAndAcceptMember(page, teamId, 'user@example.test');

        await loginAs(page, 'admin@example.test');
        await createTeamAccount(page, teamId, teamAccount);
        await createTeamCategory(page, teamId, expenseCategory, 'expense');
        await createTeamSubCategory(page, teamId, expenseCategory, expenseSubCategory);
        await createTeamCategory(page, teamId, incomeCategory, 'income');
        await createTeamSubCategory(page, teamId, incomeCategory, incomeSubCategory);
        await page.goto(`/teams/${teamId}/category-permissions`);
        const memberRole = await page.locator('option[data-role-key="team-member"]').getAttribute('value');
        await page.getByTestId('team-category-permissions-role').selectOption(memberRole);
        await page.getByLabel(incomeCategory, { exact: true }).check();
        const grantResponse = waitForAction(page, '/category-permissions/', 'PATCH');
        await page.getByTestId('team-category-permissions-save').click();
        await grantResponse;
        await createSplitTransaction(page, teamId, {
            accountName: teamAccount,
            subCategoryName: expenseSubCategory,
            transactionName,
            memberName: 'User Demo',
        });
        await closeSettlement(page, teamId);

        await loginAs(page, 'user@example.test');
        await createPersonalAccount(page, personalAccount);
        await createPersonalCategory(page, personalCategory);
        await createPersonalSubCategory(page, personalCategory, personalSubCategory);
        await createPersonalCategory(page, reclassifiedCategory);
        await createPersonalSubCategory(page, reclassifiedCategory, reclassifiedSubCategory);
        await submitSettlementPayment(page, teamId, {
            amount: '40.000',
            teamAccount,
            teamSubCategory: incomeSubCategory,
            personalAccount,
            personalSubCategory,
        });

        await loginAs(page, 'admin@example.test');
        await confirmLatestPayment(page, teamId);
        await expect(page.getByTestId('team-settlement-table').getByText(/^(Đã thanh toán một phần|Partially paid)$/i)).toBeVisible();

        await loginAs(page, 'user@example.test');
        await reclassifyPersonalSettlementTransaction(page, teamName, reclassifiedSubCategory);
        await submitSettlementPayment(page, teamId, {
            amount: '60.000',
            teamAccount,
            teamSubCategory: incomeSubCategory,
            personalAccount,
            personalSubCategory: reclassifiedSubCategory,
        });

        await loginAs(page, 'admin@example.test');
        await confirmLatestPayment(page, teamId);
        await expect(page.getByTestId('team-settlement-table').getByText(/^(Đã thanh toán|Paid)$/i)).toBeVisible();

        await page.goto(`/teams/${teamId}/reports`);
        await expect(page.getByTestId('app-shell')).toContainText(/100\s+VND/);
        await expect(page.getByTestId('app-shell')).toContainText(transactionName);
        const debt = page.getByTestId('team-report-debt');
        await expect(debt).toBeVisible();
        await expect(debt.locator('.metric-card').nth(0)).toContainText(/100\s+VND/);
        await expect(debt.locator('.metric-card').nth(1)).toContainText(/100\s+VND/);
        await expect(debt.locator('.metric-card').nth(2)).toContainText(/0\s+VND/);
    });
});

async function createTeam(page, teamName) {
    await page.goto('/teams');
    await page.getByTestId('team-create-action').click();
    const form = page.getByTestId('team-form-modal');
    await form.getByTestId('team-name').fill(teamName);
    await form.getByTestId('team-code').fill(`SETTLE-${uniqueSuffix()}`);
    await form.getByTestId('modal-primary-action').click();
    await expect(form.getByTestId('scope-creation-review')).toBeVisible();
    const response = waitForAction(page, '/teams', 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
    await page.waitForURL(/\/teams\/[a-z][a-z0-9_-]*$/);
    return decodeURIComponent(new URL(page.url()).pathname.split('/').pop());
}

async function inviteAndAcceptMember(page, teamId, email) {
    await page.goto(`/teams/${teamId}/members`);
    const logOffset = currentLogSize();
    await page.getByTestId('team-invite-action').click();
    const form = page.getByTestId('team-invite-modal');
    await form.getByTestId('team-invite-email').fill(email);
    const response = waitForAction(page, '/invitations', 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
    const invitePath = await invitationPathAfter(logOffset);

    await loginAs(page, email);
    await openRegisteredTeamInvitation(page, invitePath, laravelLog);
    await page.getByTestId('team-invitation-accept').click();
    await page.waitForURL(`**/teams/${teamId}`);
}

async function createTeamAccount(page, teamId, name) {
    await page.goto(`/teams/${teamId}/accounts`);
    await page.getByTestId('team-account-add').click();
    const form = page.getByTestId('team-account-form-modal');
    await form.getByTestId('team-account-name').fill(name);
    const response = waitForAction(page, `/teams/${teamId}/accounts`, 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
    await expect(page.getByTestId('team-account-table')).toContainText(name);
}

async function createTeamCategory(page, teamId, name, type) {
    await page.goto(`/teams/${teamId}/categories`);
    await page.getByTestId('team-category-add').click();
    const form = page.getByTestId('team-category-form-modal');
    await form.getByTestId('team-category-name').fill(name);
    if (type === 'income') {
        await selectAppOption(page, 'team-category-type-select', /Thu|Income/i);
    }
    const response = waitForAction(page, `/teams/${teamId}/categories`, 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
    await expect(page.getByText(name, { exact: true })).toBeVisible();
}

async function createTeamSubCategory(page, teamId, categoryName, subCategoryName) {
    await page.goto(`/teams/${teamId}/categories`);
    await page.getByTestId('team-sub-category-add').click();
    const form = page.getByTestId('team-sub-category-form-modal');
    await selectAppOption(page, 'team-sub-category-parent-select', categoryName);
    await form.getByTestId('team-sub-category-name').fill(subCategoryName);
    const response = waitForAction(page, `/teams/${teamId}/sub-categories`, 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
    await expect(page.getByText(subCategoryName, { exact: true })).toBeVisible();
}

async function createSplitTransaction(page, teamId, data) {
    await page.goto(`/teams/${teamId}/transactions`);
    await page.getByTestId('team-transaction-add').click();
    const form = page.getByTestId('team-transaction-form-modal');
    await selectAppOption(page, 'team-transaction-account-select', data.accountName);
    await selectAppOption(page, 'team-transaction-sub-category-select', data.subCategoryName);
    await form.getByTestId('team-transaction-name').fill(data.transactionName);
    await form.getByTestId('team-transaction-amount').fill('100.000');
    await form.locator('#team-transaction-date').fill('2026-07-06');
    await form.getByTestId('team-splits-enabled').check();
    const memberLabel = form.getByText(data.memberName, { exact: true }).locator('xpath=ancestor::label');
    await memberLabel.locator('input[type="checkbox"]').check();
    const response = waitForAction(page, `/teams/${teamId}/transactions`, 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
    await expect(page.getByTestId('team-transaction-table')).toContainText(data.transactionName);
    const row = page.getByRole('row').filter({ hasText: data.transactionName });
    const history = row.locator('details');
    await expect(history).toHaveCount(1);
    await history.locator('summary').click();
    await expect(history).toContainText('v1');
    await expect(history).toContainText(data.memberName);
    await row.getByRole('button', { name: /Sửa|Edit/ }).click();
    await form.getByTestId('team-transaction-name').fill(`${data.transactionName} revised`);
    const update = waitForAction(page, `/teams/${teamId}/transactions/`, 'POST');
    await form.getByTestId('modal-primary-action').click();
    await update;
    await expect(form).toBeHidden();
    const updatedHistory = page.getByRole('row').filter({ hasText: data.transactionName }).locator('details');
    if (! await updatedHistory.evaluate((element) => element.open)) await updatedHistory.locator('summary').click();
    await expect(updatedHistory).toContainText('v2');
    await expect(updatedHistory).toContainText('v1');
}

async function closeSettlement(page, teamId) {
    await page.goto(`/teams/${teamId}/settlements`);
    await page.getByTestId('team-close-settlement').click();
    const form = page.getByTestId('team-close-settlement-modal');
    await form.locator('#settlement-period-start').fill('2026-07-01');
    await form.locator('#settlement-period-end').fill('2026-07-31');
    await form.getByTestId('modal-primary-action').click();
    await expect(form.getByTestId('team-settlement-preview')).toBeVisible();
    const response = waitForAction(page, '/settlements/close', 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
    await expect(page.getByTestId('team-settlement-table')).toContainText('100');
}

async function createPersonalAccount(page, accountName) {
    await page.goto('/personal/finance/accounts');
    await page.getByTestId('personal-account-add').click();
    const form = page.getByTestId('personal-account-form-modal');
    await form.getByTestId('personal-account-name').fill(accountName);
    await form.getByTestId('personal-account-opening-balance').fill('1000.000');
    const response = waitForAction(page, '/personal/finance/accounts', 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
}

async function createPersonalCategory(page, categoryName) {
    await page.goto('/personal/finance/categories');
    await page.getByTestId('personal-category-add').click();
    const form = page.getByTestId('personal-category-form-modal');
    await form.getByTestId('personal-category-name').fill(categoryName);
    const response = waitForAction(page, '/personal/finance/categories', 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
}

async function createPersonalSubCategory(page, categoryName, subCategoryName) {
    await page.goto('/personal/finance/categories');
    await page.getByTestId('personal-sub-category-add').click();
    const form = page.getByTestId('personal-sub-category-form-modal');
    await selectAppOption(page, 'personal-sub-category-parent-select', categoryName);
    await form.getByTestId('personal-sub-category-name').fill(subCategoryName);
    const response = waitForAction(page, '/personal/finance/sub-categories', 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
}

async function submitSettlementPayment(page, teamId, data) {
    await page.goto(`/teams/${teamId}/settlements`);
    await page.getByTestId('team-settlement-pay').click();
    const form = page.getByTestId('team-settlement-payment-modal');
    await form.getByTestId('team-settlement-payment-amount').fill(data.amount);
    await selectAppOption(page, 'settlement-team-account-select', data.teamAccount);
    await selectAppOption(page, 'settlement-team-category-select', data.teamSubCategory);
    await selectAppOption(page, 'settlement-personal-account-select', data.personalAccount);
    await selectAppOption(page, 'settlement-personal-category-select', data.personalSubCategory);
    const response = waitForAction(page, '/payments', 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
    await expect(page.getByTestId('team-settlement-table')).toContainText(/Chờ xác nhận|Awaiting confirmation/i);
}

async function confirmLatestPayment(page, teamId) {
    await page.goto(`/teams/${teamId}/settlements`);
    const button = page.locator('[data-testid^="team-payment-confirm-"]').first();
    await expect(button).toBeVisible();
    await button.click();
    const response = waitForAction(page, '/confirm', 'POST');
    await page.getByTestId('confirm-dialog-confirm').click();
    await response;
}

async function reclassifyPersonalSettlementTransaction(page, teamName, subCategoryName) {
    await page.goto('/personal/finance/transactions');
    const row = page.getByRole('row').filter({ hasText: `Thanh toán ${teamName}` });
    await expect(row).toBeVisible();
    await row.locator('button.btn-outline-primary').click();
    const form = page.getByTestId('personal-transaction-form-modal');
    await selectAppOption(page, 'personal-transaction-sub-category-select', subCategoryName);
    const response = waitForAction(page, '/personal/finance/transactions/', 'POST');
    await form.getByTestId('modal-primary-action').click();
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

function currentLogSize() {
    return existsSync(laravelLog) ? statSync(laravelLog).size : 0;
}

async function invitationPathAfter(offset) {
    for (let attempt = 0; attempt < 30; attempt++) {
        const content = existsSync(laravelLog) ? readFileSync(laravelLog).subarray(offset).toString('utf8').replace(/=\r?\n/g, '') : '';
        const matches = [...content.matchAll(/\/team-invitations\/([A-Za-z0-9]+)/g)];
        if (matches.length) return matches.at(-1)[0];
        await new Promise((resolve) => setTimeout(resolve, 250));
    }
    throw new Error('Invitation URL was not written to the Laravel log.');
}

function uniqueSuffix() {
    return `${Date.now()}-${Math.floor(Math.random() * 1000)}`;
}
