import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test('organization portfolio does not offer project entry without project access', async ({ page }) => {
    await loginAs(page, 'user@example.test');
    expect((await page.goto('/organizations/default-organization')).status()).toBe(200);
    const row = page.getByRole('row').filter({ hasText: 'FACTORY-A' });
    await expect(row).toHaveCount(1);
    await expect(row).toContainText('Factory A');
    await expect(row.locator('a[href^="/projects/"]')).toHaveCount(0);
    await expect(page.getByTestId('organization-create-project-link')).toBeVisible();
    await expect(page.getByTestId('organization-mapping-link')).toBeVisible();
});
