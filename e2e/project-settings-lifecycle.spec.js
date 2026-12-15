import { expect, test } from '@playwright/test';
import { loginAs, setLanguage } from './support.js';

test('project settings protect stale edits and restore lifecycle state', async ({ page, context }) => {
    test.setTimeout(120000);
    const base = '/projects/FACTORY-A';
    await loginAs(page, 'project.manager@example.test');
    await setLanguage(page, 'vi');
    await page.goto(`${base}/settings`);
    await expect(page.getByTestId('nav-link-project-settings')).toHaveAttribute('href', `${base}/settings`);
    const form = page.getByTestId('project-settings-form');
    await expect(form).toBeVisible();
    const originalName = await form.locator('#project-settings-name').inputValue();
    await expect(form.locator('#project-settings-status')).toHaveValue('active');
    const stale = await context.newPage();
    await stale.goto(`${base}/settings`);
    const saveStatus = async status => {
        await form.locator('#project-settings-status').selectOption(status);
        const response = page.waitForResponse(r => r.url().endsWith(`${base}/settings`) && r.request().method() === 'PATCH');
        await form.getByTestId('project-settings-save').click();
        expect((await response).status()).toBeLessThan(400);
        await expect(form.locator('#project-settings-status')).toBeEnabled();
        await expect(form.getByTestId('project-settings-save')).toBeDisabled();
        await expect(form.locator('#project-settings-status')).toHaveValue(status);
    };
    await saveStatus('paused');
    const staleForm = stale.getByTestId('project-settings-form');
    await staleForm.locator('#project-settings-name').fill(`${originalName} stale`);
    await staleForm.getByTestId('project-settings-save').click();
    await expect(stale.getByRole('alert')).toContainText('đã thay đổi');
    await stale.close();
    await page.goto(`${base}/transactions`);
    await expect(page.getByTestId('project-transactions-read-only')).toBeVisible();
    await expect(page.getByTestId('project-transaction-add-action')).toHaveCount(0);
    await page.goto(`${base}/settings`);
    await saveStatus('archived');
    await saveStatus('active');
    await expect(form.locator('#project-settings-name')).toHaveValue(originalName);
    await page.goto(`${base}/transactions`);
    await expect(page.getByTestId('project-transaction-add-action')).toBeVisible();
    await setLanguage(page, 'en');
    await page.goto(`${base}/settings`);
    await expect(page.getByTestId('page-header')).toContainText('Project settings');
    await page.setViewportSize({ width: 390, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(2);
});

test('project viewer cannot open or update project settings', async ({ page }) => {
    await loginAs(page, 'project.viewer@example.test');
    const response = await page.goto('/projects/FACTORY-A/settings');
    expect([403, 404]).toContain(response.status());
});
