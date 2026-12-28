const roleKeys = {
    'team-owner': 'scope_role_team_owner',
    'team-admin': 'team_admin_role',
    'team-treasurer': 'scope_role_team_treasurer',
    'team-member': 'scope_role_team_member',
    'project-manager': 'scope_role_project_manager',
    'organization-owner': 'scope_role_organization_owner',
};

export function scopeRoleLabel(role, translate) {
    const key = roleKeys[role];
    return key ? translate(key, role) : role;
}
