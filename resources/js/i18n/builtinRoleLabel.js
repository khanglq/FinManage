const builtins = {
    'organization-owner': ['Organization Owner', 'scope_role_organization_owner'],
    'team-owner': ['Team Owner', 'scope_role_team_owner'],
    'team-admin': ['Team Admin', 'team_admin_role'],
    'team-treasurer': ['Team Treasurer', 'scope_role_team_treasurer'],
    'team-member': ['Team Member', 'scope_role_team_member'],
    'project-manager': ['Project Manager', 'scope_role_project_manager'],
};

export function builtinRoleLabel(name, displayName, translate) {
    const builtin = builtins[name];
    return builtin && displayName === builtin[0] ? translate(builtin[1], displayName) : (displayName || name || '');
}
