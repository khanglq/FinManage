import test from 'node:test';
import assert from 'node:assert/strict';
import { getNavigationForScope, getQuickActionsForScope } from '../../resources/js/navigation/scopeNavigation.js';
import { permissionAvailableForScope } from '../../resources/js/composables/usePermissions.js';

const forbidden = new Set([
    'personal-team-payments', 'organization-transactions',
    'team-splits',
]);

test('planned or unavailable modules do not appear as usable primary navigation', () => {
    for (const kind of ['personal', 'organization', 'project', 'team', 'admin']) {
        const page = { props: {
            activeScope: { kind, writable: true, id: 1, capabilities: ['projects.view', 'projects.update', 'reports.categories.view', 'categories.update', 'transactions.view', 'teams.members.manage', 'settings.view'] },
            auth: { permissions: ['settings.view', 'projects.view'] },
            projects: { active: { id: 1, code: 'PROJECT-A', status: 'active' }, can_open_index: true },
            availableScopes: { groups: { organizations: [{ id: 1, href: '/organizations/ORG-A', isActive: true }] } },
        } };
        const keys = getNavigationForScope(page).flatMap(group => group.items.map(item => item.key));
        assert.deepEqual(keys.filter(key => forbidden.has(key)), [], `${kind} exposes an unavailable module`);
    }
});

test('personal calendar links to the working personal calendar', () => {
    const page = { props: { activeScope: { kind: 'personal', writable: true, id: 1, capabilities: [] }, auth: { permissions: [] }, projects: {} } };
    const items = getNavigationForScope(page).flatMap(group => group.items);
    assert.equal(items.find(item => item.key === 'personal-calendar')?.href, '/personal/finance/calendar');
});

test('project settings requires the project update permission', () => {
    const page = { props: { activeScope: { kind: 'project', id: 1, writable: true, capabilities: [] },
        auth: { permissions: [] }, projects: { active: { id: 1, code: 'PROJECT-A', status: 'active' } } } };
    const items = () => getNavigationForScope(page).flatMap(group => group.items);
    assert.equal(items().some(item => item.key === 'project-settings'), false);
    page.props.activeScope.capabilities = ['projects.update'];
    assert.equal(items().find(item => item.key === 'project-settings')?.href, '/projects/PROJECT-A/settings');
});

test('project mapping status requires project category-report permission', () => {
    const page = { props: { activeScope: { kind: 'project', id: 1, writable: true, capabilities: [] },
        auth: { permissions: [] }, projects: { active: { id: 1, code: 'PROJECT-A', status: 'active' } } } };
    const items = () => getNavigationForScope(page).flatMap(group => group.items);
    assert.equal(items().some(item => item.key === 'project-mapping-status'), false);
    page.props.activeScope.capabilities = ['reports.categories.view'];
    assert.equal(items().find(item => item.key === 'project-mapping-status')?.href, '/projects/PROJECT-A/mapping-status');
});

test('invitation addresses and access audit require system user-management permission', () => {
    const page = { props: { activeScope: { kind: 'admin', capabilities: [] }, auth: { global_permissions: ['settings.view'] } } };
    const items = () => getNavigationForScope(page).flatMap(group => group.items);
    assert.equal(items().some(item => item.key === 'admin-scopes'), false);
    assert.equal(items().some(item => item.key === 'admin-invitations'), false);
    assert.equal(items().some(item => item.key === 'admin-audit-log'), false);
    assert.equal(items().some(item => item.key === 'admin-data-quality'), false);
    page.props.auth.global_permissions.push('settings.users.manage');
    assert.ok(items().some(item => item.key === 'admin-scopes'));
    assert.ok(items().some(item => item.key === 'admin-invitations'));
    assert.ok(items().some(item => item.key === 'admin-audit-log'));
    assert.ok(items().some(item => item.key === 'admin-data-quality'));
});

test('organization settings navigation is restricted to its active owner', () => {
    const page = { props: { activeScope: { kind: 'organization', id: 5, code: 'ACME', isOwner: false, capabilities: ['projects.view'] } } };
    const find = () => getNavigationForScope(page).flatMap(group => group.items).find(item => item.key === 'organization-settings');
    assert.equal(find(), undefined);
    page.props.activeScope.isOwner = true;
    assert.equal(find()?.href, '/organizations/ACME/settings');
    page.props.activeScope.isOwner = false;
    page.props.activeScope.timezoneChangeAvailable = true;
    assert.equal(find()?.href, '/organizations/ACME/settings');
});

test('archived organization remains readable but hides write actions', () => {
    const scope = { kind: 'organization', id: 5, code: 'ACME', isOwner: true, writable: false,
        capabilities: ['accounts.view', 'accounts.create', 'transactions.view', 'transactions.create', 'projects.create', 'organizations.members.manage'] };
    const page = { props: { activeScope: scope, organizationTransactionsEnabled: true } };
    assert.equal(permissionAvailableForScope('accounts.create', scope), false);
    assert.equal(permissionAvailableForScope('transactions.view', scope), true);
    assert.equal(permissionAvailableForScope('reports.export', scope), true);
    assert.deepEqual(getQuickActionsForScope(page), []);
    const items = getNavigationForScope(page).flatMap(group => group.items);
    assert.ok(items.some(item => item.key === 'organization-accounts'));
    assert.ok(items.some(item => item.key === 'organization-settings'));
    assert.equal(items.some(item => item.key === 'organization-members'), false);
});

test('organization member and role navigation follow their own scoped permissions', () => {
    const page = { props: { activeScope: { kind: 'organization', id: 5, code: 'ACME-ORG', capabilities: [] } } };
    const has = key => getNavigationForScope(page).flatMap(group => group.items).some(item => item.key === key);
    assert.equal(has('organization-members'), false);
    assert.equal(has('organization-roles'), false);
    page.props.activeScope.capabilities.push('organizations.invitations.manage');
    assert.equal(has('organization-members'), true);
    assert.equal(has('organization-roles'), false);
    page.props.activeScope.capabilities.push('organizations.roles.manage');
    assert.equal(has('organization-roles'), true);
});

test('team invitation shortcut requires access to both its page and invitation action', () => {
    const page = { props: { activeScope: { kind: 'team', id: 1, capabilities: ['teams.members.manage'] } } };
    assert.equal(getQuickActionsForScope(page).some(item => item.key === 'team-invite'), false);
    page.props.activeScope.capabilities.push('teams.invitations.manage');
    assert.equal(getQuickActionsForScope(page).some(item => item.key === 'team-invite'), true);
});

test('team settings opens the scoped settings page with its own permission', () => {
    const page = { props: { activeScope: { kind: 'team', id: 1, code: 'TEAM', capabilities: ['teams.contributions.settings.manage'] } } };
    const find = () => getNavigationForScope(page).flatMap(group => group.items).find(item => item.key === 'team-settings');
    assert.equal(find()?.href, '/teams/TEAM/settings');
    page.props.activeScope.capabilities = ['teams.contributions.view'];
    assert.equal(find(), undefined);
    page.props.activeScope.timezoneChangeAvailable = true;
    assert.equal(find()?.href, '/teams/TEAM/settings');
});

test('project and team quick actions require permission to view their destination', () => {
    for (const kind of ['project', 'team']) {
        const page = { props: { activeScope: { kind, writable: true, id: 1, capabilities: ['accounts.create'] }, projects: { active: { id: 1, code: 'PROJECT-A', status: 'active' } } } };
        assert.equal(getQuickActionsForScope(page).some(item => item.key === `${kind}-account`), false);
        page.props.activeScope.capabilities.push('accounts.view');
        assert.equal(getQuickActionsForScope(page).some(item => item.key === `${kind}-account`), true);
    }
});

test('project quick actions are hidden unless the active project is active', () => {
    const page = { props: {
        activeScope: { kind: 'project', id: 4, writable: true, capabilities: ['accounts.view', 'accounts.create'] },
        projects: { active: { id: 9, code: 'PROJECT-A', status: 'active' } },
    } };
    assert.equal(getQuickActionsForScope(page).some(item => item.key === 'project-account'), true);
    for (const status of ['paused', 'completed', 'archived', undefined]) {
        page.props.projects.active.status = status;
        assert.deepEqual(getQuickActionsForScope(page), [], String(status));
    }
    page.props.projects.active.status = 'active';
    page.props.activeScope.writable = false;
    assert.deepEqual(getQuickActionsForScope(page), [], 'inactive scope or parent');
});


test('project navigation and actions use project code in URLs', () => {
    const page = { props: { activeScope: { kind: 'project', id: 4, writable: true, capabilities: ['accounts.view', 'accounts.create', 'transactions.view'] }, projects: { active: { id: 9, code: 'PROJECT-A', status: 'active' } } } };
    const navigation = getNavigationForScope(page).flatMap(group => group.items);
    assert.ok(navigation.some(item => item.href === '/projects/PROJECT-A/transactions'));
    assert.equal(getQuickActionsForScope(page).find(item => item.key === 'project-account').href, '/projects/PROJECT-A/accounts?create=1');
});

test('organization create-project action uses organization code', () => {
    const page = { props: { activeScope: { kind: 'organization', id: 5, code: 'ACME-ORG', capabilities: ['projects.create'] } } };
    assert.equal(getQuickActionsForScope(page)[0].href, '/projects?create=1&organization_code=ACME-ORG');
});

test('organization finance navigation follows the relevant permission', () => {
    const page = { props: { activeScope: { kind: 'organization', id: 5, code: 'ACME-ORG', capabilities: ['accounts.view'] } } };
    const items = () => getNavigationForScope(page).flatMap(group => group.items);
    assert.equal(items().find(item => item.key === 'organization-accounts')?.href, '/organizations/ACME-ORG/accounts');
    assert.equal(items().some(item => item.key === 'organization-categories'), false);
    page.props.activeScope.capabilities = ['categories.view'];
    assert.equal(items().find(item => item.key === 'organization-categories')?.href, '/organizations/ACME-ORG/categories');
    assert.equal(items().some(item => item.key === 'organization-accounts'), false);
    assert.equal(items().some(item => item.key === 'organization-goals'), false);
    page.props.activeScope.capabilities = ['goals.view'];
    assert.equal(items().find(item => item.key === 'organization-goals')?.href, '/organizations/ACME-ORG/goals');
    page.props.activeScope.writable = false;
    assert.equal(items().find(item => item.key === 'organization-goals')?.href, '/organizations/ACME-ORG/goals');
    assert.equal(items().some(item => item.key === 'organization-budgets'), false);
    page.props.activeScope.capabilities = ['budgets.view'];
    assert.equal(items().find(item => item.key === 'organization-budgets')?.href, '/organizations/ACME-ORG/budgets');
    assert.equal(items().some(item => item.key === 'organization-account-report'), false);
    page.props.activeScope.capabilities = ['reports.accounts.view'];
    assert.equal(items().find(item => item.key === 'organization-account-report')?.href, '/organizations/ACME-ORG/reports/accounts');
    assert.equal(items().some(item => item.key === 'organization-calendar'), false);
    page.props.activeScope.capabilities = ['calendar.view'];
    assert.equal(items().find(item => item.key === 'organization-calendar')?.href, '/organizations/ACME-ORG/calendar');
    page.props.activeScope.capabilities = ['reports.monthly.view'];
    assert.equal(items().find(item => item.key === 'organization-monthly-report')?.href, '/organizations/ACME-ORG/reports/monthly');
    assert.equal(items().some(item => item.key === 'organization-income-expense-report'), false);
    assert.equal(items().some(item => item.key === 'organization-transaction-report'), false);
    page.props.activeScope.capabilities = ['reports.transactions.view'];
    assert.equal(items().find(item => item.key === 'organization-transaction-report')?.href, '/organizations/ACME-ORG/reports/transactions');
    page.props.activeScope.capabilities = ['reports.categories.view'];
    assert.equal(items().find(item => item.key === 'organization-category-report')?.href, '/organizations/ACME-ORG/reports/categories');
    page.props.activeScope.capabilities = ['reports.income-vs-expense.view'];
    assert.equal(items().find(item => item.key === 'organization-income-expense-report')?.href, '/organizations/ACME-ORG/reports/income-vs-expense');
});

test('organization transactions navigation requires enabled cohort and view permission', () => {
    const page = { props: {
        activeScope: { kind: 'organization', id: 5, code: 'ACME-ORG', capabilities: ['transactions.view'] },
        organizationTransactionsEnabled: false,
    } };
    const items = () => getNavigationForScope(page).flatMap(group => group.items);
    assert.equal(items().some(item => item.key === 'organization-transactions'), false);
    page.props.organizationTransactionsEnabled = true;
    assert.equal(items().find(item => item.key === 'organization-transactions')?.href, '/organizations/ACME-ORG/transactions');
    page.props.activeScope.capabilities = [];
    assert.equal(items().some(item => item.key === 'organization-transactions'), false);
});

test('organization roll-up navigation requires its explicit scoped permission', () => {
    const page = { props: { activeScope: { kind: 'organization', id: 5, code: 'ACME-ORG', capabilities: [] } } };
    const visible = () => getNavigationForScope(page).flatMap(group => group.items)
        .some(item => item.key === 'organization-rollup-report');
    assert.equal(visible(), false);
    page.props.activeScope.capabilities = ['reports.rollup.view'];
    assert.equal(visible(), true);
    page.props.activeScope.capabilities = ['projects.view'];
    assert.equal(visible(), false);
    page.props.activeScope.capabilities.push('reports.categories.view');
    assert.equal(visible(), false);
});

test('system administration links follow system permissions in every workspace', () => {
    for (const kind of ['personal', 'organization', 'project', 'team', 'admin']) {
        const page = { props: {
            activeScope: { kind, writable: true, id: 7, code: 'SCOPE', capabilities: ['transactions.view'] },
            auth: { permissions: ['transactions.view'], global_permissions: ['settings.view', 'settings.users.manage'] },
            projects: { active: { id: 3, code: 'PROJECT', status: 'active' } },
        } };
        const items = getNavigationForScope(page).flatMap(group => group.items);
        assert.ok(items.some(item => item.key === 'admin-overview'), `${kind}: missing system admin overview`);
        assert.ok(items.some(item => item.key === 'admin-users'), `${kind}: missing system user administration`);
    }
});

test('workspace permissions alone never expose system administration links', () => {
    for (const kind of ['organization', 'project', 'team']) {
        const page = { props: {
            activeScope: { kind, writable: true, id: 7, code: 'SCOPE', capabilities: ['settings.view', 'settings.users.manage'] },
            auth: { permissions: ['settings.view', 'settings.users.manage'], global_permissions: [] },
            projects: { active: { id: 3, code: 'PROJECT', status: 'active' } },
        } };
        const items = getNavigationForScope(page).flatMap(group => group.items);
        assert.equal(items.some(item => item.key.startsWith('admin-')), false, `${kind}: scoped grant leaked into system navigation`);
    }
});

test('transaction shortcuts require both viewing and creating transactions', () => {
    for (const kind of ['project', 'team']) {
        const page = { props: {
            activeScope: { kind, writable: true, id: 7, code: 'TEAM', capabilities: ['transactions.create'] },
            projects: { active: { id: 3, code: 'PROJECT', status: 'active' } },
        } };
        const find = () => getQuickActionsForScope(page).find(item => item.key === `${kind}-transaction`);
        assert.equal(find(), undefined, `${kind}: create alone cannot open the transaction list`);
        page.props.activeScope.capabilities.push('transactions.view');
        assert.ok(find(), `${kind}: view and create should expose the transaction shortcut`);
    }
});

test('team contribution shortcut requires view and record permissions', () => {
    const page = { props: { activeScope: { kind: 'team', id: 7, code: 'TEAM', capabilities: ['teams.contributions.record'] } } };
    const find = () => getQuickActionsForScope(page).find(item => item.key === 'team-contribution');
    assert.equal(find(), undefined);
    page.props.activeScope.capabilities.push('teams.contributions.view');
    assert.ok(find());
});

test('archived teams do not expose write shortcuts', () => {
    const page = { props: { activeScope: { kind: 'team', id: 7, code: 'TEAM', writable: false,
        capabilities: ['transactions.view', 'transactions.create', 'teams.contributions.view', 'teams.contributions.record'] } } };
    assert.deepEqual(getQuickActionsForScope(page), []);
    page.props.activeScope.writable = true;
    assert.ok(getQuickActionsForScope(page).some(item => item.key === 'team-transaction'));
});

test('organization navigation is rooted at its code when its entry is a report', () => {
    const page = { props: {
        activeScope: { kind: 'organization', id: 5, code: 'ACME-ORG', capabilities: ['transactions.view'] },
        organizationTransactionsEnabled: true,
        availableScopes: { groups: { organizations: [{ id: 5, href: '/organizations/ACME-ORG/roll-up-report', isActive: true }] } },
    } };
    const item = getNavigationForScope(page).flatMap(group => group.items).find(item => item.key === 'organization-transactions');
    assert.equal(item.href, '/organizations/ACME-ORG/transactions');
});
