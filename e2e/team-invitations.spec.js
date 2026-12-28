import { expect, test } from '@playwright/test';
import { existsSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { openRegisteredTeamInvitation, loginAs } from './support.js';

const laravelLog = process.env.E2E_LARAVEL_LOG;
if (!laravelLog || !path.isAbsolute(laravelLog)) {
    throw new Error('Set E2E_LARAVEL_LOG to the prepared target application log.');
}

test.describe('team invitation management', () => {
    test.setTimeout(120000);

    test('W03 - Team code rejects case-insensitive duplicates and numeric-only codes', async ({ page }) => {
        await loginAs(page, 'admin@example.test');
        const code = `team-code-${uniqueSuffix()}`;
        await page.goto('/teams');
        await page.getByTestId('team-create-action').click();
        let form = page.getByTestId('team-form-modal');
        await form.getByTestId('team-name').fill(uniqueName('Code Original'));
        await form.getByTestId('team-code').fill(code);
        await form.getByTestId('modal-primary-action').click();
        await expect(form.getByTestId('scope-creation-review')).toBeVisible();
        await form.getByTestId('modal-primary-action').click();
        await page.waitForURL(/\/teams\/[a-z][a-z0-9_-]*$/);

        await page.goto('/teams');
        await page.getByTestId('team-create-action').click();
        form = page.getByTestId('team-form-modal');
        await form.getByTestId('team-name').fill(uniqueName('Code Duplicate'));
        await form.getByTestId('team-code').fill(code.toUpperCase());
        await form.getByTestId('modal-primary-action').click();
        await expect(form.getByTestId('scope-creation-review')).toBeVisible();
        await form.getByTestId('modal-primary-action').click();
        await expect(form.locator('.invalid-feedback')).toBeVisible();
        await form.getByTestId('team-code').fill('123');
        await form.getByTestId('modal-primary-action').click();
        await expect(form.getByTestId('scope-creation-review')).toBeVisible();
        await form.getByTestId('modal-primary-action').click();
        await expect(form.locator('.invalid-feedback')).toContainText(/chữ số|numeric/i);
    });

    test('W03 - Team code is generated when the field is left empty', async ({ page }) => {
        await loginAs(page, 'admin@example.test');
        const name = uniqueName('Code Generated');
        await page.goto('/teams');
        await page.getByTestId('team-create-action').click();
        const form = page.getByTestId('team-form-modal');
        await form.getByTestId('team-name').fill(name);
        await form.getByTestId('modal-primary-action').click();
        await expect(form.getByTestId('scope-creation-review')).toBeVisible();
        await form.getByTestId('modal-primary-action').click();
        await page.waitForURL(/\/teams\/[a-z][a-z0-9_-]*$/);
        await page.goto('/teams');
        const row = page.getByTestId('team-list').locator('tr').filter({ hasText: name });
        await expect(row).toHaveCount(1);
        await expect(row.locator('td').nth(1)).toHaveText(/^team-[a-z0-9-]+$/);
    });

    test('E2E-TEAM-001 - Registered User Accepts Invitation Before Accessing Team', async ({ page }) => {
        const teamName = uniqueName('E2E Registered Team');

        await loginAs(page, 'admin@example.test');
        const teamId = await createTeam(page, teamName);
        await page.goto(`/teams/${teamId}/members`);

        const logOffset = currentLogSize();
        await inviteMember(page, 'user@example.test');
        const invitePath = await invitationPathAfter(logOffset);

        await loginAs(page, 'user@example.test');
        const denied = await page.goto(`/teams/${teamId}`, { waitUntil: 'domcontentloaded' });
        expect(denied.status()).toBe(404);

        await openRegisteredTeamInvitation(page, invitePath, laravelLog);
        await expect(page.getByTestId('team-invitation-accept')).toBeVisible();
        await page.getByTestId('team-invitation-accept').click();
        await page.waitForURL(`**/teams/${teamId}`);
        await expect(page.getByTestId('team-workspace')).toContainText(teamName);
    });

    test('E2E-TEAM-002 - Unregistered Invitee Creates Own Profile And Joins', async ({ page }) => {
        const suffix = uniqueSuffix();
        const teamName = `E2E New Member Team ${suffix}`;
        const email = `new-member-${suffix}@example.test`;

        await loginAs(page, 'admin@example.test');
        const teamId = await createTeam(page, teamName);
        await page.goto(`/teams/${teamId}/members`);

        const logOffset = currentLogSize();
        await inviteMember(page, email);
        const invitePath = await invitationPathAfter(logOffset);

        await page.context().clearCookies();
        await page.goto(invitePath);
        const form = page.getByTestId('team-invitation-register-form');
        await expect(form).toBeVisible();
        await form.getByTestId('team-invitation-register-name').fill('E2E New Member');
        await form.getByTestId('team-invitation-register-phone').fill('0901234567');
        await form.getByTestId('team-invitation-register-password').fill('password123');
        await form.getByTestId('team-invitation-register-password-confirmation').fill('password123');

        const response = waitForAction(page, `${invitePath}/register`, 'POST');
        await form.getByTestId('team-invitation-register').click();
        await response;
        await expect(page.getByTestId('team-invitation-accept')).toBeVisible();
        const denied = await page.request.get(`/teams/${teamId}`);
        expect(denied.status()).toBe(404);
        await page.getByTestId('team-invitation-accept').click();
        await page.waitForURL(`**/teams/${teamId}`);
        await expect(page.getByTestId('team-workspace')).toContainText(teamName);
    });

    test('E2E-TEAM-003 - Declined Invitation Does Not Grant Team Access', async ({ page }) => {
        const teamName = uniqueName('E2E Declined Team');

        await loginAs(page, 'admin@example.test');
        const teamId = await createTeam(page, teamName);
        await page.goto(`/teams/${teamId}/members`);

        const logOffset = currentLogSize();
        await inviteMember(page, 'user@example.test');
        const invitePath = await invitationPathAfter(logOffset);

        await loginAs(page, 'user@example.test');
        await openRegisteredTeamInvitation(page, invitePath, laravelLog);
        await expect(page.getByTestId('team-invitation-decline')).toBeVisible();
        await page.getByTestId('team-invitation-decline').click();
        await page.waitForURL('**/teams');

        const denied = await page.goto(`/teams/${teamId}`, { waitUntil: 'domcontentloaded' });
        expect(denied.status()).toBe(404);
    });
});

async function createTeam(page, teamName) {
    await page.goto('/teams');
    await page.getByTestId('team-create-action').click();

    const form = page.getByTestId('team-form-modal');
    await expect(form).toBeVisible();
    await form.getByTestId('team-name').fill(teamName);
    await form.getByTestId('team-code').fill(`TEAM-${uniqueSuffix()}`);

    await form.getByTestId('modal-primary-action').click();
    await expect(form.getByTestId('scope-creation-review')).toBeVisible();
    const response = waitForAction(page, '/teams', 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
    await page.waitForURL(/\/teams\/[a-z][a-z0-9_-]*$/);

    return decodeURIComponent(new URL(page.url()).pathname.split('/').pop());
}

async function inviteMember(page, email) {
    await page.getByTestId('team-invite-action').click();

    const form = page.getByTestId('team-invite-modal');
    await expect(form).toBeVisible();
    await form.getByTestId('team-invite-email').fill(email);

    const response = waitForAction(page, '/invitations', 'POST');
    await form.getByTestId('modal-primary-action').click();
    await response;
    await expect(form).toHaveCount(0, { timeout: 30000 });
    await expect(page.getByTestId('team-invitation-table')).toContainText(email);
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
        const content = existsSync(laravelLog)
            ? readFileSync(laravelLog).subarray(offset).toString('utf8').replace(/=\r?\n/g, '')
            : '';
        const matches = [...content.matchAll(/\/team-invitations\/([A-Za-z0-9]+)/g)];

        if (matches.length) {
            return matches.at(-1)[0];
        }

        await new Promise((resolve) => setTimeout(resolve, 250));
    }

    throw new Error('Invitation URL was not written to the Laravel log.');
}

function uniqueName(prefix) {
    return `${prefix} ${uniqueSuffix()}`;
}

function uniqueSuffix() {
    return `${Date.now()}-${Math.floor(Math.random() * 1000)}`;
}
