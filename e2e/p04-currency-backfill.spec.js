import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test('reconciled scope keeps the historical account and displays inherited currency', async ({ page }) => {
    test.skip(process.env.E2E_BACKFILL_FIXTURE !== '1' || !/^http:\/\/127\.0\.0\.1:\d+$/.test(process.env.E2E_BASE_URL || ''),
        'Requires isolated reconciled Personal fixture.');
    await loginAs(page, 'p04-backfill@example.test');
    await page.goto('/personal/finance/accounts');
    await expect(page.getByRole('row').filter({ hasText: 'Legacy' })).toContainText('100 VND');
    await page.getByTestId('personal-account-add').click();
    const modal = page.getByTestId('personal-account-form-modal');
    await expect(modal).toContainText('VND');
    await expect(modal.locator('input[id*="currency"], select[id*="currency"]')).toHaveCount(0);
    await modal.getByTestId('modal-cancel-action').click();
    await page.goto('/personal/finance/settings');
    const advanced = page.getByTestId('scope-timezone');
    await advanced.locator('summary').click();
    await expect(advanced.getByTestId('currency-conversion-required')).toBeVisible();
});
