import test from 'node:test';
import assert from 'node:assert/strict';
import { resolveCreationChoices } from '../../resources/js/scopes/scopeCreationReview.js';

test('the review resolves defaults without mutating the draft', () => {
    const draft = { name: 'Team', business_timezone: '', currency: '' };
    assert.deepEqual(resolveCreationChoices(draft, 'Asia/Ho_Chi_Minh', 'VND'), {
        business_timezone: 'Asia/Ho_Chi_Minh', currency: 'VND',
    });
    assert.equal(draft.business_timezone, '');
    assert.equal(draft.currency, '');
});

test('explicit scope choices override defaults', () => {
    assert.deepEqual(resolveCreationChoices({ business_timezone: 'Europe/London', currency: 'USD' }, 'Asia/Ho_Chi_Minh', 'VND'), {
        business_timezone: 'Europe/London', currency: 'USD',
    });
});
