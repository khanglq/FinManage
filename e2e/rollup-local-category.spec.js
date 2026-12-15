import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test('organization rollup shows mapped local project category', async ({ page }) => {
    await loginAs(page, 'admin@example.test');
    const response = await page.goto('/organizations/default-organization/roll-up-report?date_from=2026-07-01&date_to=2026-07-31');
    expect(response.status()).toBe(200);
    await expect(page.getByTestId('rollup-transaction-row').filter({ hasText: 'E2E Factory A contractor' })).toContainText(/mapping/i);
});
