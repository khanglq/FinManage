import { expect, test } from '@playwright/test';
import { loginAs, selectAppOption, setLanguage } from './support.js';

test('organization portfolio filters projects and keeps project links scoped', async ({ page }) => {
    await loginAs(page, 'user@example.test');
    await setLanguage(page, 'vi');
    expect((await page.goto('/organizations/default-organization/projects')).status()).toBe(200);
    await expect(page.getByTestId('portfolio-table')).toBeVisible();
    await expect(page.getByRole('complementary', { name: 'Điều hướng chính' }).getByRole('link', { name: 'Dự án thuộc tổ chức' })).toHaveAttribute('href', '/organizations/default-organization/projects');
    await page.getByTestId('portfolio-search').fill('FACTORY-A');
    await expect(page.getByTestId('portfolio-table').locator('tbody tr')).toHaveCount(1);
    await expect(page.getByTestId('portfolio-table')).toContainText('Factory A');
    await expect(page.getByTestId('portfolio-table').locator('a[href^="/projects/"]')).toHaveCount(0);
    await selectAppOption(page, 'portfolio-status', process.env.E2E_FACTORY_STATUS || 'Đang hoạt động');
    await expect(page.getByTestId('portfolio-table')).toContainText('Factory A');
    await page.getByTestId('portfolio-search').fill('not-a-project-20261207');
    await expect(page.getByText('Không có dự án phù hợp với bộ lọc')).toBeVisible();
    await page.getByTestId('portfolio-search').fill('');
    await setLanguage(page, 'en');
    await expect(page.getByText('Matching projects')).toBeVisible();
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(page.getByTestId('portfolio-status')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBeTruthy();
    await setLanguage(page, 'vi');
});

test('portfolio owner filter only offers owners included in the authorized organization', async ({ page }) => {
    await loginAs(page, 'user@example.test');
    await page.goto('/organizations/default-organization/projects');
    const rows = page.getByTestId('portfolio-table').locator('tbody tr');
    const owner = (await rows.first().locator('td').nth(3).innerText()).trim();
    expect(owner).not.toBe('—');
    const expectedCount = await rows.filter({ has: page.locator('td:nth-child(4)', { hasText: owner }) }).count();
    await selectAppOption(page, 'portfolio-owner', owner);
    await expect(rows).toHaveCount(expectedCount);
});
