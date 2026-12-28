import test from 'node:test';
import assert from 'node:assert/strict';
import { formatMoneyAmount, formatCurrencyAmount } from '../../resources/js/Components/moneyDisplay.js';
import { formatMoney as formatChartMoney } from '../../resources/js/Components/Charts/chartFormatters.js';

test('currency display follows language and keeps significant stored fractions', () => {
    assert.equal(formatCurrencyAmount('1000000.000', 'VND', 'vi'), '1.000.000');
    assert.equal(formatCurrencyAmount('1000000.000', 'VND', 'en'), '1,000,000');
    assert.equal(formatCurrencyAmount('1234.500', 'USD', 'vi'), '1.234,50');
    assert.equal(formatCurrencyAmount('1234.500', 'USD', 'en'), '1,234.50');
    assert.equal(formatCurrencyAmount('1.001', 'VND', 'en'), '1.001');
    assert.equal(formatCurrencyAmount('0.50000', 'VND', 'vi'), '0,5');
    assert.equal(formatCurrencyAmount('0.00000000', 'USD', 'vi'), '0,00');
    assert.equal(formatCurrencyAmount('-0.00001', 'USD', 'en'), '-0.00001');
    assert.equal(formatCurrencyAmount('-9999999999999599.001', 'VND', 'en'), '-9,999,999,999,999,599.001');
    assert.equal(formatChartMoney(1234.5, 'USD', 'en'), '1,234.50 USD');
    assert.equal(formatChartMoney(1234.5, 'USD', 'vi'), '1.234,50 USD');
});

test('money formatting retains integer precision beyond Number safe range', () => {
    assert.equal(formatMoneyAmount('9999999999999599.000', 3), '9.999.999.999.999.599,000');
    assert.equal(formatMoneyAmount('-9999999999999599.001', 3), '-9.999.999.999.999.599,001');
});

test('money formatting preserves trailing zeroes and rounds at requested precision', () => {
    assert.equal(formatMoneyAmount('1000.5', 3), '1.000,500');
    assert.equal(formatMoneyAmount('5.255', 2), '5,26');
    assert.equal(formatMoneyAmount('-5.255', 2), '-5,26');
    assert.equal(formatMoneyAmount('999.999', 2), '1.000,00');
    assert.equal(formatMoneyAmount('0', 0), '0');
});
