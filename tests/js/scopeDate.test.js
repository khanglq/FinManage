import { test } from 'node:test';
import assert from 'node:assert/strict';
import { scopeBusinessToday, scopeMonthStart, formatScopeInstant, scopeInstantDate } from '../../resources/js/composables/scopeDate.js';

test('scope date and month come from the server, including across UTC year boundaries', () => {
    const scope = { businessToday: '2027-01-01', businessTimezone: 'Asia/Ho_Chi_Minh' };
    assert.equal(scopeBusinessToday(scope), '2027-01-01');
    assert.equal(scopeMonthStart(scope), '2027-01-01');
    assert.equal(formatScopeInstant('2026-12-31T17:30:00Z', scope, 'en-GB'), '01/01/2027, 00:30');
});

test('instant projects to the scope date without showing a synthetic clock time', () => {
    assert.equal(scopeInstantDate('2026-12-16T17:00:00Z', { businessTimezone: 'Asia/Ho_Chi_Minh' }), '2026-12-17');
    assert.equal(scopeInstantDate('2026-12-16T17:00:00Z', { businessTimezone: 'America/Los_Angeles' }), '2026-12-16');
    assert.equal(scopeInstantDate('2026-12-16T17:00:00Z', {}), '—');
});

test('missing or invalid scope time data is never replaced by the device date', () => {
    assert.equal(scopeBusinessToday({}), '');
    assert.equal(scopeMonthStart({ businessToday: 'not-a-date' }), '');
    assert.equal(formatScopeInstant('2026-12-31T17:30:00Z', {}, 'en-GB'), '—');
});
