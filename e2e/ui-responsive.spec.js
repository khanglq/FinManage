import { expect, test } from '@playwright/test';
import { login, loginAs } from './support.js';

test('mobile navigation keeps keyboard focus and closes with Escape', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await loginAs(page, process.env.E2E_DRAWER_USER || 'admin@example.test', process.env.E2E_DRAWER_PASSWORD || 'password');

    const opener = page.getByTestId('mobile-menu-button');
    const drawer = page.getByTestId('app-sidebar');
    await opener.focus();
    await page.keyboard.press('Enter');
    await expect(drawer).toHaveClass(/is-open/);
    await expect.poll(() => drawer.evaluate(element => element.contains(document.activeElement))).toBe(true);
    for (let i = 0; i < 30; i++) {
        await page.keyboard.press('Tab');
        expect(await drawer.evaluate(element => element.contains(document.activeElement))).toBe(true);
    }
    for (let i = 0; i < 30; i++) {
        await page.keyboard.press('Shift+Tab');
        expect(await drawer.evaluate(element => element.contains(document.activeElement))).toBe(true);
    }
    await page.keyboard.press('Escape');
    await expect(drawer).not.toHaveClass(/is-open/);
    await expect(opener).toBeFocused();
    await opener.click();
    await expect(drawer).toHaveClass(/is-open/);
    await page.getByTestId('sidebar-overlay').click({ position: { x: 2, y: 2 } });
    await expect(drawer).not.toHaveClass(/is-open/);
    await expect(opener).toBeFocused();
});

test('mobile shell opens and closes the navigation drawer', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await login(page);

    await expect(page.getByTestId('mobile-menu-button')).toBeVisible();
    await page.getByTestId('mobile-menu-button').click();
    await expect(page.getByTestId('app-sidebar')).toHaveClass(/is-open/);
    await page.getByTestId('sidebar-overlay').click();
    await expect(page.getByTestId('app-sidebar')).not.toHaveClass(/is-open/);
});

test('core pages do not create document-level horizontal overflow', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await loginAs(page, 'user@example.test');

    for (const path of ['/dashboard', '/organizations/default-organization/transactions', '/organizations/default-organization/accounts', '/organizations/default-organization/reports/transactions', '/organizations/default-organization/calendar']) {
        await page.goto(path);
        await expect(page.getByTestId('app-shell')).toBeVisible();
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        expect(overflow).toBeLessThanOrEqual(2);
    }
});

test('mobile list toolbars keep content padded away from card edges', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await loginAs(page, 'user@example.test');

    await page.goto('/organizations/default-organization/transactions');
    const filters = page.getByTestId('organization-transaction-filters');
    await expect(filters).toBeVisible();
    const filterBox = await filters.boundingBox();
    expect(filterBox).not.toBeNull();
    expect(filterBox.x).toBeGreaterThanOrEqual(14);
    expect(390 - filterBox.x - filterBox.width).toBeGreaterThanOrEqual(14);

    for (const path of ['/organizations/default-organization/accounts', '/settings/users']) {
        if (path === '/settings/users') await login(page);
        await page.goto(path);
        const table = page.locator('.data-table-shell').first();
        const card = table.locator('xpath=ancestor::*[contains(concat(" ", normalize-space(@class), " "), " content-card ")][1]');
        const toolbar = table.locator('.data-table-toolbar').first();
        const toolbarContent = toolbar.locator('xpath=./*').first();

        await expect(toolbar).toBeVisible();

        const cardBox = await card.boundingBox();
        const toolbarBox = await toolbarContent.boundingBox();

        expect(cardBox).not.toBeNull();
        expect(toolbarBox).not.toBeNull();
        expect(Math.round(toolbarBox.x - cardBox.x)).toBeGreaterThanOrEqual(14);
        expect(Math.round(cardBox.x + cardBox.width - toolbarBox.x - toolbarBox.width)).toBeGreaterThanOrEqual(14);
    }
});
