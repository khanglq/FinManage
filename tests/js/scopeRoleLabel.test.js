import test from 'node:test';
import assert from 'node:assert/strict';
import { scopeRoleLabel } from '../../resources/js/i18n/scopeRoleLabel.js';

test('built-in role names are translated while custom role names are preserved', () => {
    const translate = (key, fallback) => ({ scope_role_team_owner: 'Chủ đội nhóm' }[key] || fallback);
    assert.equal(scopeRoleLabel('team-owner', translate), 'Chủ đội nhóm');
    assert.equal(scopeRoleLabel('Finance reviewer', translate), 'Finance reviewer');
});

test('team admin role is shown using the translated label', () => {
    const translate = (key, fallback) => ({ team_admin_role: 'Quản trị viên' }[key] || fallback);
    assert.equal(scopeRoleLabel('team-admin', translate), 'Quản trị viên');
});
