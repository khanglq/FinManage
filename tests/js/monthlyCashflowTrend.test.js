import test from 'node:test';
import assert from 'node:assert/strict';
import { monthlyCashflowTrends } from '../../resources/js/Pages/Reports/monthlyCashflowTrend.js';

test('monthly trend keeps currencies separate and uses actual income and expense only', () => {
    const result = monthlyCashflowTrends([
        { month: '2026-01', currency: 'VND', income_total: '100.000', expense_total: '40.000', upcoming_expense_total: '10.000' },
        { month: '2026-02', currency: 'VND', income_total: '20.000', expense_total: '30.000', upcoming_income_total: '8.000' },
        { month: '2026-01', currency: 'USD', income_total: '2.250', expense_total: '0.000' },
    ]);

    assert.deepEqual(result, [
        { currency: 'VND', safe: true, rows: [
            { month: '2026-01', income: '100.000', expense: '40.000' },
            { month: '2026-02', income: '20.000', expense: '30.000' },
        ] },
        { currency: 'USD', safe: true, rows: [
            { month: '2026-01', income: '2.250', expense: '0.000' },
        ] },
    ]);
});

test('chart is withheld when numeric conversion would lose stored precision', () => {
    assert.deepEqual(monthlyCashflowTrends([
        { month: '2026-01', currency: 'VND', income_total: '9999999999999599.001', expense_total: '0.000' },
    ]), [{ currency: 'VND', safe: false, rows: [{ month: '2026-01', income: '9999999999999599.001', expense: '0.000' }] }]);
    assert.deepEqual(monthlyCashflowTrends([]), []);
});
