import assert from 'node:assert/strict';
import { test } from 'node:test';
import { builtinRoleLabel } from '../../resources/js/i18n/builtinRoleLabel.js';

test('built-in role names use translations while custom labels stay unchanged', () => {
    const t = (key) => ({ scope_role_team_member: 'Thành viên', scope_role_project_manager: 'Quản lý dự án', scope_role_organization_owner: 'Chủ tổ chức' })[key];
    assert.equal(builtinRoleLabel('team-member', 'Team Member', t), 'Thành viên');
    assert.equal(builtinRoleLabel('project-manager', 'Project Manager', t), 'Quản lý dự án');
    assert.equal(builtinRoleLabel('organization-owner', 'Organization Owner', t), 'Chủ tổ chức');
    assert.equal(builtinRoleLabel('team-member', 'Nhóm riêng của tôi', t), 'Nhóm riêng của tôi');
    assert.equal(builtinRoleLabel('custom-role', 'Custom role', t), 'Custom role');
});
