import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { csrfRequest, login } from './support.js';

test('paused Project rejects account, budget and goal creation', async ({ page }) => {
    const fixture = JSON.parse(readFileSync(process.env.E2E_PROJECT_FIXTURE_FILE, 'utf8'));
    const code = fixture.projects.factoryA.code;
    const name = `E2E paused write probe ${Date.now()}`;
    await login(page);
    await page.goto(`/projects/${code}/transactions`);
    const account = await csrfRequest(page, 'POST', `/projects/${code}/accounts`, {
        form: { name, opening_balance: '0.000', type: 'cash', currency: 'VND', is_active: '1' },
    });
    const budget = await csrfRequest(page, 'POST', `/projects/${code}/budgets`, {
        form: { sub_category_id: String(fixture.categories.projectLabor.id), period_start: '2075-04-01', amount: '1000.000', currency_snapshot: 'VND', is_active: '1' },
    });
    const goal = await csrfRequest(page, 'POST', `/projects/${code}/goals`, {
        form: { name, opening_amount: '0.000', target_amount: '1000.000', deposit_amount: '0.000' },
    });
    expect.soft(account.status(), 'account creation').toBe(404);
    expect.soft(budget.status(), 'budget creation').toBe(404);
    expect.soft(goal.status(), 'goal creation').toBe(404);
});
