import {
    BarChart3,
    Building2,
    CalendarDays,
    ClipboardList,
    FolderKanban,
    FolderTree,
    Gauge,
    Goal,
    HandCoins,
    ReceiptText,
    Scale,
    Settings,
    ShieldCheck,
    Tags,
    UserRound,
    Users,
    WalletCards,
} from '@lucide/vue';

function activeScope(page) {
    return page.props.activeScope || { kind: 'none', id: null, capabilities: [] };
}

function capabilitySetFor(page, scope = activeScope(page)) {
    if (scope.kind && scope.kind !== 'personal' && Array.isArray(scope.capabilities)) {
        return new Set(scope.capabilities);
    }

    return new Set(page.props.auth?.permissions || []);
}

function canShow(item, capabilities, systemCapabilities) {
    if (item.visible === false) {
        return false;
    }

    const permissions = item.permissions || (item.permission ? [item.permission] : []);

    const requiredCapabilities = item.permissionScope === 'system' ? systemCapabilities : capabilities;
    return permissions.every((permission) => requiredCapabilities.has(permission));
}

function filterGroups(groups, capabilities, systemCapabilities) {
    return groups
        .map((group) => ({
            ...group,
            items: group.items.filter((item) => item.href).filter((item) => canShow(item, capabilities, systemCapabilities)),
        }))
        .filter((group) => group.items.length > 0);
}

function activeProjectId(page) {
    return page.props.projects?.active?.code || null;
}

function organizationBaseHref(page, scope = activeScope(page)) {
    const organizations = page.props.availableScopes?.groups?.organizations || [];
    const activeOrganization = organizations.find((item) => Number(item.id) === Number(scope.id));

    return scope.code ? `/organizations/${encodeURIComponent(scope.code)}` : (activeOrganization?.href || null);
}

function projectHref(page, path = '') {
    const projectId = activeProjectId(page);

    return projectId ? `/projects/${encodeURIComponent(projectId)}${path}` : null;
}

function teamHref(scope, path = '') {
    return scope.code ? `/teams/${encodeURIComponent(scope.code)}${path}` : null;
}

function organizationHref(page, path = '') {
    const baseHref = organizationBaseHref(page);

    return baseHref ? `${baseHref}${path}` : null;
}

export function getNavigationForScope(page) {
    const scope = activeScope(page);
    const capabilities = capabilitySetFor(page, scope);
    const systemCapabilities = new Set(page.props.auth?.global_permissions || []);
    const filterNavigation = (groups) => filterGroups(groups, capabilities, systemCapabilities);

    if (scope.kind === 'personal') {
        return filterNavigation([
            {
                key: 'personal-workspace',
                labelKey: 'personal_finance',
                items: [
                    { key: 'personal-finance', labelKey: 'personal_finance', href: '/personal/finance', icon: Gauge, exact: true },
                    { key: 'personal-transactions', labelKey: 'personal_transactions', href: '/personal/finance/transactions', icon: ReceiptText },
                    { key: 'personal-accounts', labelKey: 'personal_accounts', href: '/personal/finance/accounts', icon: WalletCards },
                    { key: 'personal-categories', labelKey: 'personal_categories', href: '/personal/finance/categories', icon: FolderTree },
                    { key: 'personal-budgets', labelKey: 'personal_budgets', href: '/personal/finance/budgets', icon: ClipboardList },
                    { key: 'personal-goals', labelKey: 'personal_goals', href: '/personal/finance/goals', icon: Goal },
                    { key: 'personal-calendar', labelKey: 'personal_calendar_upcoming', href: '/personal/finance/calendar', icon: CalendarDays },
                    { key: 'personal-reports', labelKey: 'personal_reports', href: '/personal/finance/reports/hub', activePrefix: '/personal/finance/reports', icon: BarChart3 },
                    { key: 'personal-team-payments', labelKey: 'personal_team_payments', href: '/personal/finance/team-payments', icon: Scale, visible: false },
                    { key: 'personal-contributions', labelKey: 'personal_team_contributions', href: '/personal/finance/contributions', icon: HandCoins },
                    { key: 'personal-finance-settings', labelKey: 'personal_finance_settings', href: '/personal/finance/settings', icon: Settings },
                ],
            },
            {
                key: 'workspace-switching',
                labelKey: 'workspace_switching',
                items: [
                    { key: 'team-workspaces', labelKey: 'team_workspaces', href: '/teams', icon: Users },
                    {
                        key: 'project-workspaces',
                        labelKey: 'project_workspaces',
                        href: '/projects',
                        icon: FolderKanban,
                        visible: Boolean(page.props.projects?.can_open_index),
                    },
                ],
            },
            adminGroup(),
        ]);
    }

    if (scope.kind === 'organization') {
        return filterNavigation([
            {
                key: 'organization-workspace',
                labelKey: 'organization_workspace',
                items: [
                    { key: 'organization-overview', labelKey: 'organization_overview', href: organizationHref(page), icon: Building2, exact: true, permission: 'projects.view' },
                    { key: 'organization-profile', labelKey: 'organization_profile', href: organizationHref(page, '/profile'), icon: Building2, exact: true },
                    { key: 'organization-projects', labelKey: 'organization_projects', href: organizationHref(page, '/projects'), icon: FolderKanban, exact: true, permission: 'projects.view' },
                    { key: 'organization-transactions', labelKey: 'organization_transactions', href: organizationHref(page, '/transactions'), icon: ReceiptText, exact: true, permission: 'transactions.view', visible: Boolean(page.props.organizationTransactionsEnabled) },
                    { key: 'organization-accounts', labelKey: 'organization_accounts', href: organizationHref(page, '/accounts'), icon: WalletCards, exact: true, permission: 'accounts.view' },
                    { key: 'organization-categories', labelKey: 'organization_categories', href: organizationHref(page, '/categories'), icon: FolderTree, exact: true, permission: 'categories.view' },
                    { key: 'organization-budgets', labelKey: 'budgets', href: organizationHref(page, '/budgets'), icon: ClipboardList, exact: true, permission: 'budgets.view' },
                    { key: 'organization-goals', labelKey: 'goals', href: organizationHref(page, '/goals'), icon: Goal, exact: true, permission: 'goals.view' },
                    { key: 'organization-account-report', labelKey: 'reports_accounts', href: organizationHref(page, '/reports/accounts'), icon: BarChart3, exact: true, permission: 'reports.accounts.view' },
                    { key: 'organization-reports', labelKey: 'reports_all', href: organizationHref(page, '/reports'), icon: BarChart3, exact: true, permission: 'reports.view' },
                    { key: 'organization-transaction-report', labelKey: 'reports_transactions', href: organizationHref(page, '/reports/transactions'), icon: BarChart3, exact: true, permission: 'reports.transactions.view' },
                    { key: 'organization-category-report', labelKey: 'common_category_report', href: organizationHref(page, '/reports/categories'), icon: BarChart3, exact: true, permission: 'reports.categories.view' },
                    { key: 'organization-monthly-report', labelKey: 'reports_monthly', href: organizationHref(page, '/reports/monthly'), icon: BarChart3, exact: true, permission: 'reports.monthly.view' },
                    { key: 'organization-income-expense-report', labelKey: 'reports_income_expense', href: organizationHref(page, '/reports/income-vs-expense'), icon: BarChart3, exact: true, permission: 'reports.income-vs-expense.view' },
                    { key: 'organization-calendar', labelKey: 'calendar', href: organizationHref(page, '/calendar'), icon: CalendarDays, exact: true, permission: 'calendar.view' },
                    { key: 'organization-category-mappings', labelKey: 'organization_category_mappings', href: organizationHref(page, '/category-mappings'), icon: Tags, exact: true, permissions: ['projects.view', 'categories.update'], visible: scope.writable !== false },
                    { key: 'organization-rollup-report', labelKey: 'organization_rollup_report', href: organizationHref(page, '/roll-up-report'), icon: BarChart3, exact: true, permission: 'reports.rollup.view' },
                    { key: 'organization-members', labelKey: 'organization_members', href: organizationHref(page, '/members'), icon: Users, exact: true, visible: scope.writable !== false && (capabilities.has('organizations.members.manage') || capabilities.has('organizations.invitations.manage')) },
                    { key: 'organization-roles', labelKey: 'organization_roles', href: organizationHref(page, '/roles'), icon: ShieldCheck, exact: true, permission: 'organizations.roles.manage', visible: scope.writable !== false },
                    { key: 'organization-settings', labelKey: 'organization_settings', href: organizationHref(page, '/settings'), icon: Settings, exact: true, visible: Boolean(scope.isOwner || scope.timezoneChangeAvailable) },
                ],
            },
            adminGroup(),
        ]);
    }

    if (scope.kind === 'project') {
        return filterNavigation([
            {
                key: 'project-workspace',
                labelKey: 'project_workspace',
                testid: 'project-nav-group',
                items: [
                    { key: 'project-dashboard', labelKey: 'project_dashboard_menu', href: projectHref(page), icon: Gauge, exact: true, permission: 'dashboard.view' },
                    { key: 'project-transactions', labelKey: 'project_transactions_menu', href: projectHref(page, '/transactions'), icon: ReceiptText, permission: 'transactions.view' },
                    { key: 'project-accounts', labelKey: 'project_accounts_menu', href: projectHref(page, '/accounts'), icon: WalletCards, permission: 'accounts.view' },
                    { key: 'project-categories', labelKey: 'project_categories_menu', href: projectHref(page, '/categories'), icon: FolderTree, permission: 'categories.view' },
                    { key: 'project-budgets', labelKey: 'project_budgets_menu', href: projectHref(page, '/budgets'), icon: ClipboardList, permission: 'budgets.view' },
                    { key: 'project-goals', labelKey: 'project_goals_menu', href: projectHref(page, '/goals'), icon: Goal, permission: 'goals.view' },
                    { key: 'project-reports', labelKey: 'project_reports_menu', href: projectHref(page, '/reports/hub'), activePrefix: projectHref(page, '/reports'), icon: BarChart3, permission: 'reports.categories.view' },
                    { key: 'project-mapping-status', labelKey: 'project_mapping_status', href: projectHref(page, '/mapping-status'), icon: Tags, permission: 'reports.categories.view' },
                    { key: 'project-members', labelKey: 'project_members_menu', href: projectHref(page, '/members'), icon: Users, permission: 'projects.members.manage' },
                    { key: 'project-roles', labelKey: 'project_roles_menu', href: projectHref(page, '/roles'), icon: ShieldCheck, permission: 'projects.roles.manage' },
                    { key: 'project-settings', labelKey: 'project_settings', href: projectHref(page, '/settings'), icon: Settings, permission: 'projects.update' },
                ],
            },
            {
                key: 'workspace-switching',
                labelKey: 'workspace_switching',
                items: [
                    { key: 'all-projects', labelKey: 'all_project_workspaces', href: '/projects', icon: FolderKanban, visible: Boolean(page.props.projects?.can_open_index) },
                ],
            },
            adminGroup(),
        ]);
    }

    if (scope.kind === 'team') {
        return filterNavigation([
            {
                key: 'team-workspace',
                labelKey: 'team_workspace',
                items: [
                    { key: 'team-overview', labelKey: 'team_overview', href: teamHref(scope), icon: Gauge, exact: true, permission: 'teams.view' },
                    { key: 'team-accounts', labelKey: 'team_accounts', href: teamHref(scope, '/accounts'), icon: WalletCards, permission: 'accounts.view' },
                    { key: 'team-transactions', labelKey: 'team_transactions', href: teamHref(scope, '/transactions'), icon: ReceiptText, permission: 'transactions.view' },
                    { key: 'team-categories', labelKey: 'team_categories', href: teamHref(scope, '/categories'), icon: FolderTree, permission: 'categories.view' },
                    { key: 'team-contributions', labelKey: 'team_contributions', href: teamHref(scope, '/contributions'), icon: HandCoins, permission: 'teams.contributions.view' },
                    { key: 'team-splits', labelKey: 'team_splits', href: teamHref(scope, '/splits'), icon: ClipboardList, permission: 'transactions.view', visible: false },
                    { key: 'team-settlements', labelKey: 'team_settlements', href: teamHref(scope, '/settlements'), icon: Scale, permission: 'teams.settlements.view' },
                    { key: 'team-members', labelKey: 'team_members', href: teamHref(scope, '/members'), icon: Users, permission: 'teams.members.manage' },
                    { key: 'team-roles', labelKey: 'team_roles', href: teamHref(scope, '/roles'), icon: ShieldCheck, permission: 'teams.members.manage' },
                    { key: 'team-reports', labelKey: 'team_reports', href: teamHref(scope, '/reports/hub'), activePrefix: teamHref(scope, '/reports'), icon: BarChart3, permission: 'reports.view' },
                    { key: 'team-settings', labelKey: 'team_settings', href: teamHref(scope, '/settings'), icon: Settings, visible: capabilities.has('teams.contributions.settings.manage') || Boolean(scope.timezoneChangeAvailable || scope.isOwner) },
                ],
            },
            {
                key: 'workspace-switching',
                labelKey: 'workspace_switching',
                items: [
                    { key: 'all-teams', labelKey: 'all_team_workspaces', href: '/teams', icon: Users },
                ],
            },
            adminGroup(),
        ]);
    }

    if (scope.kind === 'admin') {
        return filterNavigation([adminGroup()]);
    }

    return filterNavigation([
        {
            key: 'fallback',
            labelKey: 'workspace_switching',
            items: [
                { key: 'personal-finance', labelKey: 'personal_finance', href: '/personal/finance', icon: Gauge },
                { key: 'team-workspaces', labelKey: 'team_workspaces', href: '/teams', icon: Users },
            ],
        },
        adminGroup(),
    ]);
}

export function getQuickActionsForScope(page) {
    const scope = activeScope(page);
    const capabilities = capabilitySetFor(page, scope);

    if (scope.kind === 'personal') {
        return [
            { key: 'personal-income', href: '/personal/finance/transactions?create=income', icon: ReceiptText, titleKey: 'add_income', fallback: 'Add income' },
            { key: 'personal-expense', href: '/personal/finance/transactions?create=expense', icon: ReceiptText, titleKey: 'add_expense', fallback: 'Add expense' },
            { key: 'personal-account', href: '/personal/finance/accounts?create=1', icon: WalletCards, titleKey: 'add_account', fallback: 'Add account' },
            { key: 'personal-category', href: '/personal/finance/categories?create=1', icon: Tags, titleKey: 'add_category', fallback: 'Add category' },
            { key: 'personal-budget', href: '/personal/finance/budgets?create=1', icon: ClipboardList, titleKey: 'add_budget', fallback: 'Add budget' },
            { key: 'personal-goal', href: '/personal/finance/goals?create=1', icon: Goal, titleKey: 'add_goal', fallback: 'Add goal' },
        ];
    }

    if (scope.kind === 'project') {
        if (page.props.projects?.active?.status !== 'active' || scope.writable !== true) return [];
        return [
            { key: 'project-income', href: projectHref(page, '/transactions?create=income'), icon: ReceiptText, titleKey: 'add_income', fallback: 'Add income', permissions: ['transactions.view', 'transactions.create'] },
            { key: 'project-transaction', href: projectHref(page, '/transactions?create=expense'), icon: ReceiptText, titleKey: 'add_expense', fallback: 'Add expense', permissions: ['transactions.view', 'transactions.create'] },
            { key: 'project-account', href: projectHref(page, '/accounts?create=1'), icon: WalletCards, titleKey: 'add_project_account', fallback: 'Add project account', permissions: ['accounts.view', 'accounts.create'] },
            { key: 'project-budget', href: projectHref(page, '/budgets?create=1'), icon: ClipboardList, titleKey: 'add_budget', fallback: 'Add budget', permissions: ['budgets.view', 'budgets.create'] },
            { key: 'project-category', href: projectHref(page, '/categories?create=1'), icon: Tags, titleKey: 'add_category', fallback: 'Add category', permissions: ['categories.view', 'categories.create'] },
            { key: 'project-goal', href: projectHref(page, '/goals?create=1'), icon: Goal, titleKey: 'add_goal', fallback: 'Add goal', permissions: ['goals.view', 'goals.create'] },
            { key: 'project-invite', href: projectHref(page, '/members?invite=1'), icon: UserRound, titleKey: 'invite_member', fallback: 'Invite member', permission: 'projects.members.manage' },
        ].filter((item) => canShow(item, capabilities));
    }

    if (scope.kind === 'team') {
        if (scope.writable === false) return [];
        return [
            { key: 'team-income', href: teamHref(scope, '/transactions?create=income'), icon: ReceiptText, titleKey: 'add_income', fallback: 'Add income', permissions: ['transactions.view', 'transactions.create'] },
            { key: 'team-transaction', href: teamHref(scope, '/transactions?create=expense'), icon: ReceiptText, titleKey: 'add_expense', fallback: 'Add expense', permissions: ['transactions.view', 'transactions.create'] },
            { key: 'team-account', href: teamHref(scope, '/accounts?create=1'), icon: WalletCards, titleKey: 'add_account', fallback: 'Add account', permissions: ['accounts.view', 'accounts.create'] },
            { key: 'team-category', href: teamHref(scope, '/categories?create=1'), icon: Tags, titleKey: 'add_category', fallback: 'Add category', permissions: ['categories.view', 'categories.create'] },
            { key: 'team-contribution', href: teamHref(scope, '/contributions?record=1'), icon: HandCoins, titleKey: 'record_contribution', fallback: 'Record contribution', permissions: ['teams.contributions.view', 'teams.contributions.record'] },
            { key: 'team-invite', href: teamHref(scope, '/members?invite=1'), icon: UserRound, titleKey: 'invite_member', fallback: 'Invite member', permissions: ['teams.members.manage', 'teams.invitations.manage'] },
        ].filter((item) => canShow(item, capabilities));
    }

    if (scope.kind === 'organization') {
        if (scope.writable === false) return [];
        return [
            { key: 'organization-project', href: scope.code ? `/projects?create=1&organization_code=${encodeURIComponent(scope.code)}` : null, icon: FolderKanban, titleKey: 'add_project', fallback: 'Add project', permission: 'projects.create' },
        ].filter((item) => canShow(item, capabilities));
    }

    return [];
}

export function getSearchConfigForScope(page) {
    const scope = activeScope(page);
    const capabilities = capabilitySetFor(page, scope);

    if (scope.kind === 'personal') {
        return {
            titleKey: 'app_search_personal_placeholder',
            fallback: 'Search personal transactions, accounts, reports',
        };
    }

    if (scope.kind === 'project' && ['transactions.view', 'accounts.view', 'reports.categories.view'].some((permission) => capabilities.has(permission))) {
        return {
            titleKey: 'app_search_project_placeholder',
            fallback: 'Search this project workspace',
        };
    }

    if (scope.kind === 'team' && ['transactions.view', 'accounts.view', 'reports.view'].some((permission) => capabilities.has(permission))) {
        return {
            titleKey: 'app_search_team_placeholder',
            fallback: 'Search this team workspace',
        };
    }

    if (scope.kind === 'organization' && ['projects.view', 'reports.categories.view'].some((permission) => capabilities.has(permission))) {
        return {
            titleKey: 'app_search_organization_placeholder',
            fallback: 'Search projects, mappings, roll-up reports',
        };
    }

    if (scope.kind === 'admin') {
        return {
            titleKey: 'app_search_admin_placeholder',
            fallback: 'Search users, scopes, invitations, audit',
        };
    }

    return null;
}

function adminGroup() {
    return {
        key: 'admin',
        labelKey: 'nav_admin',
        items: [
            { key: 'admin-overview', labelKey: 'admin_overview', href: '/admin', icon: Gauge, exact: true, permission: 'settings.view' },
            { key: 'admin-users', labelKey: 'users', href: '/admin/users', icon: Users, exact: true, activeUrls: ['/settings/users'], permission: 'settings.users.manage' },
            { key: 'admin-scopes', labelKey: 'admin_scopes', href: '/admin/scopes', icon: FolderTree, exact: true, permission: 'settings.users.manage' },
            { key: 'admin-invitations', labelKey: 'admin_invitations', href: '/admin/invitations', icon: UserRound, exact: true, permission: 'settings.users.manage' },
            { key: 'admin-data-quality', labelKey: 'admin_data_quality', href: '/admin/data-quality', icon: ClipboardList, exact: true, permission: 'settings.users.manage' },
            { key: 'admin-audit-log', labelKey: 'admin_audit_log', href: '/admin/audit-log', icon: ReceiptText, exact: true, permission: 'settings.users.manage' },
            { key: 'admin-settings', labelKey: 'system_settings', href: '/admin/settings', icon: Settings, exact: true, activeUrls: ['/settings', '/settings/profile', '/settings/roles'], permission: 'settings.view' },
        ].map((item) => ({ ...item, permissionScope: 'system' })),
    };
}
