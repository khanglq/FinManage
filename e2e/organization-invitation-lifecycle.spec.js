import { expect, test } from '@playwright/test';
import { login, loginAs } from './support.js';

test('Organization invitation forms explain that an archived scope is unavailable', async ({ page, browser, baseURL }) => {
    test.setTimeout(180000);
    const settings = '/organizations/E2E-LIFECYCLE-20261207/settings';
    const guestContext = await browser.newContext({ baseURL, ignoreHTTPSErrors: true });
    const guest = await guestContext.newPage();
    let archived = false;
    try {
        await login(page);
        await guest.goto('/organization-invitations/e2e-org-register-lifecycle-token');
        await guest.getByTestId('organization-invitation-register-name').fill('E2E blocked registration');
        await guest.getByTestId('organization-invitation-register-password').fill('password123');
        await guest.getByTestId('organization-invitation-register-password-confirmation').fill('password123');
        await page.goto(settings);
        await page.getByTestId('organization-settings-toggle').click();
        await page.getByTestId('confirm-dialog-confirm').click();
        await expect(page.getByTestId('organization-settings-toggle')).toContainText('Khôi phục');
        archived = true;
        const registration = guest.waitForResponse((response) => response.request().method() === 'POST' && response.url().endsWith('/register'));
        await guest.getByTestId('organization-invitation-register').click();
        expect((await registration).status()).toBe(302);
        await expect(guest.getByTestId('organization-invitation-scope-unavailable')).toContainText('tạm ngưng');
        await guestContext.close();
        await page.getByTestId('organization-settings-toggle').click();
        await page.getByTestId('confirm-dialog-confirm').click();
        await expect(page.getByTestId('organization-settings-toggle')).toContainText('Lưu trữ');
        archived = false;
        const inviteeContext = await browser.newContext({ baseURL, ignoreHTTPSErrors: true });
        try {
            const invitee = await inviteeContext.newPage();
            await loginAs(invitee, 'user@example.test');
            await invitee.goto('/organization-invitations/e2e-org-decline-lifecycle-token');
            await expect(invitee.getByTestId('organization-invitation-decline')).toBeVisible();
            await page.getByTestId('organization-settings-toggle').click();
            await page.getByTestId('confirm-dialog-confirm').click();
            await expect(page.getByTestId('organization-settings-toggle')).toContainText('Khôi phục');
            archived = true;
            const decline = invitee.waitForResponse((response) => response.request().method() === 'POST' && response.url().endsWith('/decline'));
            await invitee.getByTestId('organization-invitation-decline').click();
            expect((await decline).status()).toBe(302);
            await expect(invitee.getByTestId('organization-invitation-scope-unavailable')).toContainText('tạm ngưng');
        } finally {
            await inviteeContext.close();
        }
    } finally {
        await guestContext.close();
        if (archived) {
            await page.goto(settings);
            await page.getByTestId('organization-settings-toggle').click();
            await page.getByTestId('confirm-dialog-confirm').click();
            await expect(page.getByTestId('organization-settings-toggle')).toContainText('Lưu trữ');
        }
    }
});
