import test from 'node:test';
import assert from 'node:assert/strict';
import { webcrypto } from 'node:crypto';
import { newGoalProgressIntent } from '../../resources/js/composables/goalProgressIntent.js';

if (!globalThis.crypto) globalThis.crypto = webcrypto;

test('goal deposit uses the server date of the active scope', () => {
    const intent = newGoalProgressIntent({ businessToday: '2026-12-16', businessTimezone: 'America/Los_Angeles' });
    assert.equal(intent.recorded_on, '2026-12-16');
    assert.ok(intent.idempotency_key);
});

test('goal deposit leaves the date empty if no scope date is available', () => {
    assert.equal(newGoalProgressIntent({}).recorded_on, '');
});
