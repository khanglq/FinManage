import { expect, test } from '@playwright/test';
import { loginAs } from './support.js';

test('Project forms and CSV template load the new local category contract on dev', async ({ page }) => {
    const errors = [];
    page.on('response', r => { if (r.url().includes('/assets/') && r.status() >= 400) errors.push(r.url()); });
    await loginAs(page, 'admin@example.test');
    await page.goto('/projects/E2E-1783140672162/transactions');
    await page.getByTestId('project-transaction-add-action').click();
    await expect(page.getByTestId('project-transaction-project-category-select')).toBeVisible();
    await page.getByTestId('modal-close').click();
    const template = await page.evaluate(async () => {
        const response = await fetch('/projects/E2E-1783140672162/transactions/import-template', { credentials: 'same-origin' });
        return { status: response.status, url: response.url, contentType: response.headers.get('content-type'), text: await response.text() };
    });
    expect(template.status, `url=${template.url}`).toBe(200);
    expect(template.contentType, `url=${template.url}`).toContain('text/csv');
    expect(template.text.split(/\r?\n/)[0]).toContain('account_id,sub_category_id,');
    expect(template.text.split(/\r?\n/)[0]).not.toContain('project_sub_category_id');
    await page.goto('/projects/E2E-1783140672162/budgets');
    await page.getByTestId('project-budget-add-action').click();
    await expect(page.getByTestId('project-budget-project-category-select')).toBeVisible();
    await page.getByTestId('modal-close').click();
    expect(errors).toEqual([]);
});
