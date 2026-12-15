import test from 'node:test';
import assert from 'node:assert/strict';
import { sumReportAmounts, subtractReportAmounts } from '../../resources/js/Pages/Reports/reportMoneyMath.js';

test('report totals preserve three decimal places beyond floating-point precision', () => {
    assert.equal(sumReportAmounts(Array(61).fill('10000000000.001')), '610000000000.061');
    assert.equal(subtractReportAmounts('610000000000.061', '0.002'), '610000000000.059');
});

test('report totals preserve negative signs and reject malformed amounts', () => {
    assert.equal(sumReportAmounts(['-2.001', '1.000']), '-1.001');
    assert.throws(() => sumReportAmounts(['1.0005']));
});
