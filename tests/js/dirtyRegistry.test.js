import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createDirtyRegistry } from '../../resources/js/navigation/dirtyRegistry.js';

test('only active changed forms block navigation and unregister removes the guard', () => {
    const registry = createDirtyRegistry();
    let changed = false;
    const unregister = registry.register({ isDirty: () => changed });
    assert.equal(registry.isDirty(), false);
    changed = true;
    assert.equal(registry.isDirty(), true);
    unregister();
    assert.equal(registry.isDirty(), false);
});

test('focus returns to the most recently active dirty form', () => {
    const registry = createDirtyRegistry();
    const calls = [];
    registry.register({ isDirty: () => true, focus: () => calls.push('first') });
    registry.register({ isDirty: () => true, focus: () => calls.push('second') });
    registry.focusLast();
    assert.deepEqual(calls, ['second']);
});

test('focus tracks the most recently focused form, not registration order', () => {
    const registry = createDirtyRegistry();
    const calls = [];
    const first = { isDirty: () => true, focus: () => calls.push('first') };
    registry.register(first);
    registry.register({ isDirty: () => true, focus: () => calls.push('second') });
    registry.activate(first);
    registry.focusLast();
    assert.deepEqual(calls, ['first']);
});
