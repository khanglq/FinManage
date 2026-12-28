import test from 'node:test';
import assert from 'node:assert/strict';
import { personalReportDrilldown, projectReportDrilldown, teamReportDrilldown } from '../../resources/js/Pages/Reports/reportDrilldown.js';

test('team detail preserves an uncategorized report row and scope', () => {
    const url = new URL(teamReportDrilldown('team A', { date_from: '2026-01-01' }, { subCategoryId: null, currency: 'VND' }), 'http://localhost');
    assert.equal(url.pathname, '/teams/team%20A/reports/transactions/all');
    assert.equal(url.searchParams.get('report_uncategorized'), '1');
    assert.equal(url.searchParams.get('report_currency'), 'VND');
});

test('project detail retains scope, month intersection, direction and currency', () => {
    const result = projectReportDrilldown('PROJECT X', { date_from: '2026-01-15', date_to: '2026-02-28', type: 'expense', account_id: 7 }, { month: '2026-01', currency: 'USD', subCategoryId: 8 });
    const url = new URL(result, 'http://localhost');
    assert.equal(url.pathname, '/projects/PROJECT%20X/reports/transactions/all');
    assert.equal(url.searchParams.get('date_from'), '2026-01-15');
    assert.equal(url.searchParams.get('date_to'), '2026-01-31');
    assert.equal(url.searchParams.get('type'), 'expense');
    assert.equal(url.searchParams.get('account_id'), '7');
    assert.equal(url.searchParams.get('sub_category_id'), '8');
    assert.equal(url.searchParams.get('report_currency'), 'USD');
});

test('monthly detail intersects the report period and retains its other filters', () => {
    const url = personalReportDrilldown({ date_from: '2026-01-15', date_to: '2026-03-10',
        type: 'expense', account_id: 7, sub_category_id: 9 }, { month: '2026-01', currency: 'USD' });
    const parsed = new URL(url, 'https://example.test');
    assert.equal(parsed.pathname, '/personal/finance/transactions');
    assert.equal(parsed.searchParams.get('date_from'), '2026-01-15');
    assert.equal(parsed.searchParams.get('date_to'), '2026-01-31');
    assert.equal(parsed.searchParams.get('report_direction'), 'expense');
    assert.equal(parsed.searchParams.get('account_id'), '7');
    assert.equal(parsed.searchParams.get('sub_category_id'), '9');
    assert.equal(parsed.searchParams.get('report_currency'), 'USD');
    assert.equal(parsed.searchParams.get('report_view'), '1');
});

test('category detail retains the report period and distinguishes uncategorized rows', () => {
    const url = personalReportDrilldown({ date_from: '2026-02-01', date_to: '2026-02-28' },
        { subCategoryId: null, currency: 'VND' });
    const parsed = new URL(url, 'https://example.test');
    assert.equal(parsed.searchParams.get('date_from'), '2026-02-01');
    assert.equal(parsed.searchParams.get('date_to'), '2026-02-28');
    assert.equal(parsed.searchParams.get('report_uncategorized'), '1');
    assert.equal(parsed.searchParams.has('sub_category_id'), false);
});
