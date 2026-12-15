import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const specs = [
    'project-finance', 'category-mapping-rollup', 'personal-finance',
    'team-settlement', 'team-invitations', 'team-contributions',
];

test('browser specs do not reset or seed an unrelated application database', () => {
    for (const spec of specs) {
        const source = readFileSync(new URL(`../../e2e/${spec}.spec.js`, import.meta.url), 'utf8');
        assert.doesNotMatch(source, /db:seed|migrate:(fresh|refresh)|seedProjectFinance|seedBaseData/, spec);
    }
});
