import { expect, test } from '@playwright/test';
import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { openRegisteredTeamInvitation, csrfRequest, loginAs, selectAppOption } from './support.js';

const laravelLog = process.env.E2E_LARAVEL_LOG;
if (!laravelLog || !path.isAbsolute(laravelLog)) {
    throw new Error('Set E2E_LARAVEL_LOG to the prepared target application log.');
}
const contributionDate = '2026-07-06';

test.describe.serial('team contribution workflow', () => {
    test.setTimeout(480000);

    test('E2E-CONTRIBUTION-001 - Member And Treasurer Complete Independent Contribution Flows', async ({ page }) => {
        const suffix = uniqueSuffix();
        const teamName = `E2E Contribution Team ${suffix}`;
        const teamAccount = `Contribution Fund ${suffix}`;
        const teamCategory = `Team Funding ${suffix}`;
        const teamSubCategory = `Member Contribution ${suffix}`;
        const personalAccount = `Personal Contribution Wallet ${suffix}`;
        const personalCategory = `Personal Team Support ${suffix}`;
        const personalSubCategory = `Team Contribution Expense ${suffix}`;
        const rejectionReason = `Rejected contribution ${suffix}`;

        await loginAs(page, 'admin@example.test');
        const teamId = await createTeam(page, teamName);
        await inviteAndAcceptMember(page, teamId, 'user@example.test');

        await loginAs(page, 'admin@example.test');
        await createTeamAccount(page, teamId, teamAccount);
        await createTeamCategory(page, teamId, teamCategory, 'income');
        await createTeamSubCategory(page, teamId, teamCategory, teamSubCategory);
        await configureContributionSettings(page, teamId, teamAccount, teamSubCategory);

        await loginAs(page, 'user@example.test');
        await page.goto(`/teams/${teamId}/contributions`);
        await expect(page.getByTestId('team-contribution-record')).toHaveCount(0);
        await expect(page.locator('[data-testid^="team-contribution-confirm-"]')).toHaveCount(0);
        const forbiddenRecordResponse = await csrfRequest(page, 'POST', `/teams/${teamId}/contributions/record`, {
            data: {},
        });
        expect(forbiddenRecordResponse.status()).toBe(403);

        await createPersonalAccount(page, personalAccount);
        await createPersonalCategory(page, personalCategory);
        await createPersonalSubCategory(page, personalCategory, personalSubCategory);

        const firstPayload = await submitPersonalContribution(page, {
            teamName,
            personalAccount,
            personalSubCategory,
            amount: '125.000',
            description: `First contribution ${suffix}`,
        });
        const duplicateResponse = await csrfRequest(page, 'POST', '/personal/finance/contributions', {
            data: firstPayload,
        });
        expect(duplicateResponse.status()).toBeLessThan(400);
        await page.reload();
        await expect(page.getByTestId('personal-contribution-table').getByRole('row').filter({ hasText: teamName })).toHaveCount(1);

        await loginAs(page, 'admin@example.test');
        await page.goto(`/teams/${teamId}/contributions`);
        await expect(page.getByTestId('team-contribution-table')).not.toContainText(personalAccount);
        await expect(page.getByTestId('team-contribution-table')).not.toContainText(personalSubCategory);
        await confirmLatestContribution(page, teamId);
        await expect(page.getByTestId('team-contribution-table')).toContainText(/confirmed|xác nhận/i);

        await loginAs(page, 'user@example.test');
        await submitPersonalContribution(page, {
            teamName,
            personalAccount,
            personalSubCategory,
            amount: '75.000',
            description: `Rejected contribution ${suffix}`,
        });

        await loginAs(page, 'admin@example.test');
        await page.goto(`/teams/${teamId}/contributions`);
        await rejectLatestContribution(page, teamId, rejectionReason);
        await expect(page.getByTestId('team-contribution-table')).toContainText(rejectionReason);

        await recordTeamContribution(page, teamId, {
            memberName: 'User Demo',
            amount: '50.000',
        });
        await expect(page.getByTestId('team-contribution-table')).toContainText(/Đội nhóm ghi nhận|team recorded/i);

        await page.goto(`/teams/${teamId}/reports`);
        await expect(page.getByTestId('team-report-transactions')).toContainText(/125[,.]000/);
        await expect(page.getByTestId('team-report-transactions')).toContainText(/50[,.]000/);
        await expect(page.getByTestId('team-report-transactions')).not.toContainText(/75[,.]000/);

        await loginAs(page, 'user@example.test');
        await page.goto(`/personal/finance/transactions?search=${encodeURIComponent(teamName)}`);
        await expect(page.getByTestId('personal-transaction-table').getByRole('row').filter({ hasText: teamName })).toHaveCount(2);

        await page.goto('/personal/finance/contributions');
        let contributionRows = page.getByTestId('personal-contribution-table').getByRole('row').filter({ hasText: teamName });
        if (await contributionRows.count() !== 3) {
            await page.getByRole('navigation', { name: /Phân trang|Pagination/i }).getByRole('link', { name: /Sau|Next/i }).click();
            contributionRows = page.getByTestId('personal-contribution-table').getByRole('row').filter({ hasText: teamName });
        }
        await expect(contributionRows).toHaveCount(3);
        await expect(contributionRows.filter({ hasText: rejectionReason })).toContainText(/Từ chối|Rejected/i);
    });
});

async function createTeam(page, teamName) {
    await page.goto('/teams');
    await page.getByTestId('team-create-action').click();
    const form = page.getByTestId('team-form-modal');
    await form.getByTestId('team-name').fill(teamName);
    await form.getByTestId('team-code').fill(`CONTRIB-${uniqueSuffix()}`);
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

async function configureContributionSettings(page, teamId, accountName, subCategoryName) {
    await page.goto(`/teams/${teamId}/contributions`);
    await selectAppOption(page, 'team-contribution-default-account-select', accountName);
    await selectAppOption(page, 'team-contribution-default-category-select', subCategoryName);
    const response = waitForAction(page, `/teams/${teamId}/contribution-settings`, 'PUT');
    await page.getByTestId('team-contribution-settings-form').getByRole('button', { name: /Lưu|Save/i }).click();
    await response;
    await expect(page.getByTestId('team-contribution-record')).toBeEnabled();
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

async function submitPersonalContribution(page, data) {
    await page.goto('/personal/finance/contributions');
    await page.getByTestId('personal-contribution-add').click();
    const form = page.getByTestId('personal-contribution-modal');
    await selectAppOption(page, 'personal-contribution-team-select', data.teamName);
    await selectAppOption(page, 'personal-contribution-account-select', data.personalAccount);
    await selectAppOption(page, 'personal-contribution-category-select', data.personalSubCategory);
    await form.getByTestId('personal-contribution-amount').fill(data.amount);
    await form.getByTestId('personal-contribution-date').fill(contributionDate);
    await form.locator('#personal-contribution-description').fill(data.description);

    const request = page.waitForRequest(
        (candidate) => candidate.url().includes('/personal/finance/contributions')
            && candidate.method() === 'POST',
    );
    const response = waitForAction(page, '/personal/finance/contributions', 'POST');
    await form.getByTestId('modal-primary-action').click();
    const actionRequest = await request;
    await response;
    await expect(form).toHaveCount(0, { timeout: 30000 });
    await expect(page.getByTestId('personal-contribution-table')).toContainText(data.teamName);

    return actionRequest.postDataJSON();
}

async function confirmLatestContribution(page, teamId) {
    const button = page.locator('[data-testid^="team-contribution-confirm-"]').first();
    await expect(button).toBeVisible();
    const response = waitForAction(page, `/teams/${teamId}/contributions/`, 'POST');
    await button.click();
    await response;
}

async function rejectLatestContribution(page, teamId, reason) {
    const button = page.locator('[data-testid^="team-contribution-reject-"]').first();
    await expect(button).toBeVisible();
    await button.click();
    const form = page.getByTestId('team-contribution-reject-modal');
    await form.getByTestId('team-contribution-rejection-reason').fill(reason);
    const response = waitForAction(page, `/teams/${teamId}/contributions/`, 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
    await expect(form).toHaveCount(0, { timeout: 30000 });
}

async function recordTeamContribution(page, teamId, data) {
    await page.getByTestId('team-contribution-record').click();
    const form = page.getByTestId('team-contribution-record-modal');
    await selectAppOption(page, 'team-contribution-member-select', data.memberName);
    await form.getByTestId('team-contribution-amount').fill(data.amount);
    await form.getByTestId('team-contribution-date').fill(contributionDate);
    const response = waitForAction(page, `/teams/${teamId}/contributions/record`, 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
    await expect(form).toHaveCount(0, { timeout: 30000 });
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

        if (matches.length) {
            return matches.at(-1)[0];
        }

        await new Promise((resolve) => setTimeout(resolve, 250));
    }

    throw new Error('Invitation URL was not written to the Laravel log.');
}

function uniqueSuffix() {
    return `${Date.now()}-${Math.floor(Math.random() * 1000)}`;
}
