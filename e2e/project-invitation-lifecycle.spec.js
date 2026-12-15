import { expect, test } from '@playwright/test';
import { login, loginAs } from './support.js';

test('a Project invitation cannot register or decline after its Organization is archived', async ({ page, browser, baseURL }) => {
    test.setTimeout(180000);
    const orgSettings = '/organizations/E2E-LIFECYCLE-20261207/settings';
    const guestContext = await browser.newContext({ baseURL, ignoreHTTPSErrors: true });
    const guest = await guestContext.newPage();
    let archived = false;
    try {
        await login(page);
        expect((await guest.goto('/project-invitations/e2e-register-lifecycle-token')).status()).toBe(200);
        await expect(guest.getByTestId('project-invitation-register-form')).toBeVisible();
        await guest.getByTestId('project-invitation-register-name').fill('E2E blocked registration');
        await guest.getByTestId('project-invitation-register-password').fill('password123');
        await guest.getByTestId('project-invitation-register-password-confirmation').fill('password123');

        expect((await page.goto(orgSettings)).status()).toBe(200);
        await page.getByTestId('organization-settings-toggle').click();
        await page.getByTestId('confirm-dialog-confirm').click();
        await expect(page.getByTestId('organization-settings-toggle')).toContainText('Khôi phục');
        archived = true;
        const registration = guest.waitForResponse((response) => response.request().method() === 'POST' && response.url().endsWith('/register'));
        await guest.getByTestId('project-invitation-register').click();
        expect((await registration).status()).toBe(302);
        await expect(guest.getByTestId('project-invitation-scope-unavailable')).toContainText('tạm ngưng');
        await guestContext.close();

        await page.getByTestId('organization-settings-toggle').click();
        await page.getByTestId('confirm-dialog-confirm').click();
        await expect(page.getByTestId('organization-settings-toggle')).toContainText('Lưu trữ');
        archived = false;

        const inviteeContext = await browser.newContext({ baseURL, ignoreHTTPSErrors: true });
        try {
            const invitee = await inviteeContext.newPage();
            await loginAs(invitee, 'user@example.test');
            expect((await invitee.goto('/project-invitations/e2e-decline-lifecycle-token')).status()).toBe(200);
            await expect(invitee.getByTestId('project-invitation-decline')).toBeVisible();
            await page.getByTestId('organization-settings-toggle').click();
            await page.getByTestId('confirm-dialog-confirm').click();
            await expect(page.getByTestId('organization-settings-toggle')).toContainText('Khôi phục');
            archived = true;
            const decline = invitee.waitForResponse((response) => response.request().method() === 'POST' && response.url().endsWith('/decline'));
            await invitee.getByTestId('project-invitation-decline').click();
            expect((await decline).status()).toBe(302);
            await expect(invitee.getByTestId('project-invitation-scope-unavailable')).toContainText('tạm ngưng');
        } finally {
            await inviteeContext.close();
        }
    } finally {
        await guestContext.close();
        if (archived) {
            await page.goto(orgSettings);
            await page.getByTestId('organization-settings-toggle').click();
            await page.getByTestId('confirm-dialog-confirm').click();
            await expect(page.getByTestId('organization-settings-toggle')).toContainText('Lưu trữ');
        }
    }
});
