import test from 'node:test';
import assert from 'node:assert/strict';
import { formatMoneyAmount } from '../../resources/js/Components/moneyDisplay.js';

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
