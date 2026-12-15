import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test('searchable select keeps its border and project color control stays compact', async ({ page }) => {
    await loginAs(page, 'project.manager@example.test');
    await page.goto('/projects/FACTORY-A/transactions');
    await page.getByTestId('project-transaction-add-action').click();
    const select = page.getByTestId('project-transaction-account-select').locator('.multiselect');
    await expect(select).toBeVisible();
    const geometry = await select.evaluate((element) => {
        const parent = element.getBoundingClientRect();
        const input = element.querySelector('.multiselect-search').getBoundingClientRect();
        return { top: input.top - parent.top, bottom: parent.bottom - input.bottom };
    });
    expect(geometry.top).toBeGreaterThanOrEqual(0.5);
    expect(geometry.bottom).toBeGreaterThanOrEqual(0.5);
    const search = select.locator('.multiselect-search');
    await search.fill('test');
    await expect(search).toHaveValue('test');

    await page.goto('/projects/FACTORY-A/categories');
    await page.getByTestId('project-category-add-action').click();
    const color = page.locator('#project-category-color');
    await expect(color).toBeVisible();
    const size = await color.boundingBox();
    expect(size.width).toBeGreaterThanOrEqual(32);
    expect(size.width).toBeLessThanOrEqual(64);
});

test('personal filters stay inset and category actions do not stretch with long names', async ({ page }) => {
    await loginAs(page, 'admin@example.test');
    await page.goto('/personal/finance/transactions');
    const card = page.locator('.content-card').filter({ has: page.locator('form.row') }).first();
    const form = card.locator('form.row').first();
    const inset = await form.evaluate((element) => {
        const input = element.querySelector('input').getBoundingClientRect();
        const card = element.closest('.content-card').getBoundingClientRect();
        return input.left - card.left;
    });
    expect(inset).toBeGreaterThanOrEqual(12);

    await page.goto('/personal/finance/categories');
    const row = page.locator('.compact-list-item').filter({ has: page.locator('button') }).first();
    await expect(row).toBeVisible();
    await row.locator('.fw-semibold').first().evaluate((element) => { element.textContent = 'Tên hạng mục rất dài '.repeat(12); });
    const buttons = row.locator(':scope > div:first-child > div:last-child button');
    const bounds = await buttons.evaluateAll((elements) => elements.map((element) => element.getBoundingClientRect().toJSON()));
    expect(bounds.length).toBeGreaterThan(1);
    expect(Math.max(...bounds.map((box) => box.height))).toBeLessThanOrEqual(44);
    expect(Math.max(...bounds.map((box) => box.top)) - Math.min(...bounds.map((box) => box.top))).toBeLessThan(2);
});

test('long personal category names keep actions visible on a narrow screen', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 812 });
    await loginAs(page, 'admin@example.test');
    await page.goto('/personal/finance/categories');
    const row = page.locator('.compact-list-item').filter({ has: page.locator('button') }).first();
    await expect(row).toBeVisible();
    await row.locator('.fw-semibold').first().evaluate((element) => { element.textContent = 'HạngMục'.repeat(35); });
    const boxes = await row.locator(':scope > div:first-child > div:last-child button').evaluateAll((buttons) => buttons.map((button) => button.getBoundingClientRect().toJSON()));
    expect(boxes.length).toBeGreaterThan(1);
    expect(Math.max(...boxes.map((box) => box.right))).toBeLessThanOrEqual(375);
    expect(Math.max(...boxes.map((box) => box.height))).toBeLessThanOrEqual(44);
    expect(Math.max(...boxes.map((box) => box.top)) - Math.min(...boxes.map((box) => box.top))).toBeLessThan(2);
});

test('long project category names keep actions visible on a narrow screen', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 812 });
    await loginAs(page, 'project.manager@example.test');
    await page.goto('/projects/FACTORY-A/categories');
    const row = page.locator('[data-testid^="project-category-row-"]').filter({ has: page.locator('button') }).first();
    await expect(row).toBeVisible();
    await row.locator('.fw-semibold').first().evaluate((element) => { element.textContent = 'HạngMục'.repeat(35); });
    const boxes = await row.locator(':scope > div:first-child > div:last-child button').evaluateAll((buttons) => buttons.map((button) => button.getBoundingClientRect().toJSON()));
    expect(boxes.length).toBeGreaterThan(1);
    expect(Math.max(...boxes.map((box) => box.right))).toBeLessThanOrEqual(375);
    expect(Math.max(...boxes.map((box) => box.height))).toBeLessThanOrEqual(44);
    expect(Math.max(...boxes.map((box) => box.top)) - Math.min(...boxes.map((box) => box.top))).toBeLessThan(2);
});
