import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

for (const [kind, path] of [['budget', 'budgets'], ['goal', 'goals']]) {
    test(`Organization selector opens the scoped page for a ${kind}-only reader`, async ({ page }) => {
        await loginAs(page, `e2e-${kind}-only-20261207@example.test`);
        await page.getByTestId('scope-switcher-trigger').click();
        const entry = page.getByTestId('scope-switcher-organization-130');
        await expect(entry).toHaveAttribute('href', `/organizations/E2E-LIFECYCLE-20261207/${path}`);
        await entry.click();
        await expect(page).toHaveURL(new RegExp(`/organizations/E2E-LIFECYCLE-20261207/${path}$`));
        await expect(page.getByTestId(`${kind}-add-action`)).toHaveCount(0);
    });
}
