import test from 'node:test';
import assert from 'node:assert/strict';
import { equalSplitPreview } from '../../resources/js/Components/Teams/equalSplitPreview.js';

test('equal split preview uses VND units and prioritizes the creator regardless of position', () => {
    assert.deepEqual(equalSplitPreview('100', 'VND', [1, 2, 3], 3), { 1: '33.000', 2: '33.000', 3: '34.000' });
    assert.deepEqual(equalSplitPreview('101', 'VND', [1, 2, 3], 2), { 1: '34.000', 2: '34.000', 3: '33.000' });
    assert.deepEqual(equalSplitPreview('100', 'VND', [1, 2, 3], 4), { 1: '34.000', 2: '33.000', 3: '33.000' });
});

test('equal split preview uses cents and refuses invalid or too small amounts', () => {
    assert.deepEqual(equalSplitPreview('1.00', 'USD', [1, 2, 3], 3), { 1: '0.330', 2: '0.330', 3: '0.340' });
    assert.equal(equalSplitPreview('1', 'VND', [1, 2], 1), null);
    assert.equal(equalSplitPreview('1.001', 'USD', [1], 1), null);
    assert.equal(equalSplitPreview('20', 'EUR', [1], 1), null);
});
