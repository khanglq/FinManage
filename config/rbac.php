<?php

return [
    'groups' => [
        'dashboard' => [
            'label_key' => 'rbac_group_dashboard',
            'description_key' => 'rbac_group_dashboard_description',
            'sort_order' => 10,
            'permissions' => [
                'dashboard.view' => [
                    'label_key' => 'permission_dashboard_view',
                    'description_key' => 'permission_dashboard_view_description',
                ],
            ],
        ],
        'accounts' => [
            'label_key' => 'rbac_group_accounts',
            'description_key' => 'rbac_group_accounts_description',
            'sort_order' => 20,
            'permissions' => [
                'accounts.view' => [
                    'label_key' => 'permission_accounts_view',
                    'description_key' => 'permission_accounts_view_description',
                ],
                'accounts.balance.view' => [
                    'label_key' => 'permission_accounts_balance_view',
                    'description_key' => 'permission_accounts_balance_view_description',
                ],
                'accounts.create' => [
                    'label_key' => 'permission_accounts_create',
                    'description_key' => 'permission_accounts_create_description',
                ],
                'accounts.update' => [
                    'label_key' => 'permission_accounts_update',
                    'description_key' => 'permission_accounts_update_description',
                ],
                'accounts.delete' => [
                    'label_key' => 'permission_accounts_delete',
                    'description_key' => 'permission_accounts_delete_description',
                ],
            ],
        ],
        'organizations' => [
            'label_key' => 'rbac_group_organizations',
            'description_key' => 'rbac_group_organizations_description',
            'sort_order' => 24,
            'permissions' => [
                'organizations.profile.update' => [
                    'label_key' => 'permission_organizations_profile_update',
                    'description_key' => 'permission_organizations_profile_update_description',
                ],
                'organizations.members.manage' => [
                    'label_key' => 'permission_organizations_members_manage',
                    'description_key' => 'permission_organizations_members_manage_description',
                ],
                'organizations.invitations.manage' => [
                    'label_key' => 'permission_organizations_invitations_manage',
                    'description_key' => 'permission_organizations_invitations_manage_description',
                ],
                'organizations.roles.manage' => [
                    'label_key' => 'permission_organizations_roles_manage',
                    'description_key' => 'permission_organizations_roles_manage_description',
                ],
            ],
        ],
        'projects' => [
            'label_key' => 'rbac_group_projects',
            'description_key' => 'rbac_group_projects_description',
            'sort_order' => 25,
            'permissions' => [
                'projects.view' => [
                    'label_key' => 'permission_projects_view',
                    'description_key' => 'permission_projects_view_description',
                ],
                'projects.create' => [
                    'label_key' => 'permission_projects_create',
                    'description_key' => 'permission_projects_create_description',
                ],
                'projects.update' => [
                    'label_key' => 'permission_projects_update',
                    'description_key' => 'permission_projects_update_description',
                ],
                'projects.delete' => [
                    'label_key' => 'permission_projects_delete',
                    'description_key' => 'permission_projects_delete_description',
                ],
                'projects.members.manage' => [
                    'label_key' => 'permission_projects_members_manage',
                    'description_key' => 'permission_projects_members_manage_description',
                ],
                'projects.roles.manage' => [
                    'label_key' => 'permission_projects_roles_manage',
                    'description_key' => 'permission_projects_roles_manage_description',
                ],
            ],
        ],
        'teams' => [
            'label_key' => 'rbac_group_teams',
            'description_key' => 'rbac_group_teams_description',
            'sort_order' => 26,
            'permissions' => [
                'teams.view' => [
                    'label_key' => 'permission_teams_view',
                    'description_key' => 'permission_teams_view_description',
                ],
                'teams.create' => [
                    'label_key' => 'permission_teams_create',
                    'description_key' => 'permission_teams_create_description',
                ],
                'teams.update' => [
                    'label_key' => 'permission_teams_update',
                    'description_key' => 'permission_teams_update_description',
                ],
                'teams.members.manage' => [
                    'label_key' => 'permission_teams_members_manage',
                    'description_key' => 'permission_teams_members_manage_description',
                ],
                'teams.invitations.manage' => [
                    'label_key' => 'permission_teams_invitations_manage',
                    'description_key' => 'permission_teams_invitations_manage_description',
                ],
                'teams.settlements.view' => [
                    'label_key' => 'permission_teams_settlements_view',
                    'description_key' => 'permission_teams_settlements_view_description',
                ],
                'teams.settlements.manage' => [
                    'label_key' => 'permission_teams_settlements_manage',
                    'description_key' => 'permission_teams_settlements_manage_description',
                ],
                'teams.settlements.confirm' => [
                    'label_key' => 'permission_teams_settlements_confirm',
                    'description_key' => 'permission_teams_settlements_confirm_description',
                ],
                'teams.contributions.view' => [
                    'label_key' => 'permission_teams_contributions_view',
                    'description_key' => 'permission_teams_contributions_view_description',
                ],
                'teams.contributions.create' => [
                    'label_key' => 'permission_teams_contributions_create',
                    'description_key' => 'permission_teams_contributions_create_description',
                ],
                'teams.contributions.record' => [
                    'label_key' => 'permission_teams_contributions_record',
                    'description_key' => 'permission_teams_contributions_record_description',
                ],
                'teams.contributions.confirm' => [
                    'label_key' => 'permission_teams_contributions_confirm',
                    'description_key' => 'permission_teams_contributions_confirm_description',
                ],
                'teams.contributions.settings.manage' => [
                    'label_key' => 'permission_teams_contributions_settings_manage',
                    'description_key' => 'permission_teams_contributions_settings_manage_description',
                ],
            ],
        ],
        'categories' => [
            'label_key' => 'rbac_group_categories',
            'description_key' => 'rbac_group_categories_description',
            'sort_order' => 30,
            'permissions' => [
                'categories.view' => [
                    'label_key' => 'permission_categories_view',
                    'description_key' => 'permission_categories_view_description',
                ],
                'categories.create' => [
                    'label_key' => 'permission_categories_create',
                    'description_key' => 'permission_categories_create_description',
                ],
                'categories.update' => [
                    'label_key' => 'permission_categories_update',
                    'description_key' => 'permission_categories_update_description',
                ],
                'categories.delete' => [
                    'label_key' => 'permission_categories_delete',
                    'description_key' => 'permission_categories_delete_description',
                ],
            ],
        ],
        'transactions' => [
            'label_key' => 'rbac_group_transactions',
            'description_key' => 'rbac_group_transactions_description',
            'sort_order' => 40,
            'permissions' => [
                'transactions.view' => [
                    'label_key' => 'permission_transactions_view',
                    'description_key' => 'permission_transactions_view_description',
                ],
                'transactions.create' => [
                    'label_key' => 'permission_transactions_create',
                    'description_key' => 'permission_transactions_create_description',
                ],
                'transactions.update' => [
                    'label_key' => 'permission_transactions_update',
                    'description_key' => 'permission_transactions_update_description',
                ],
                'transactions.delete' => [
                    'label_key' => 'permission_transactions_delete',
                    'description_key' => 'permission_transactions_delete_description',
                ],
                'transactions.import' => [
                    'label_key' => 'permission_transactions_import',
                    'description_key' => 'permission_transactions_import_description',
                ],
                'transactions.export' => [
                    'label_key' => 'permission_transactions_export',
                    'description_key' => 'permission_transactions_export_description',
                ],
                'transactions.pay' => [
                    'label_key' => 'permission_transactions_pay',
                    'description_key' => 'permission_transactions_pay_description',
                ],
            ],
        ],
        'budgets' => [
            'label_key' => 'rbac_group_budgets',
            'description_key' => 'rbac_group_budgets_description',
            'sort_order' => 50,
            'permissions' => [
                'budgets.view' => [
                    'label_key' => 'permission_budgets_view',
                    'description_key' => 'permission_budgets_view_description',
                ],
                'budgets.create' => [
                    'label_key' => 'permission_budgets_create',
                    'description_key' => 'permission_budgets_create_description',
                ],
                'budgets.update' => [
                    'label_key' => 'permission_budgets_update',
                    'description_key' => 'permission_budgets_update_description',
                ],
                'budgets.delete' => [
                    'label_key' => 'permission_budgets_delete',
                    'description_key' => 'permission_budgets_delete_description',
                ],
            ],
        ],
        'goals' => [
            'label_key' => 'rbac_group_goals',
            'description_key' => 'rbac_group_goals_description',
            'sort_order' => 60,
            'permissions' => [
                'goals.view' => [
                    'label_key' => 'permission_goals_view',
                    'description_key' => 'permission_goals_view_description',
                ],
                'goals.create' => [
                    'label_key' => 'permission_goals_create',
                    'description_key' => 'permission_goals_create_description',
                ],
                'goals.update' => [
                    'label_key' => 'permission_goals_update',
                    'description_key' => 'permission_goals_update_description',
                ],
                'goals.delete' => [
                    'label_key' => 'permission_goals_delete',
                    'description_key' => 'permission_goals_delete_description',
                ],
                'goals.deposit' => [
                    'label_key' => 'permission_goals_deposit',
                    'description_key' => 'permission_goals_deposit_description',
                ],
            ],
        ],
        'calendar' => [
            'label_key' => 'rbac_group_calendar',
            'description_key' => 'rbac_group_calendar_description',
            'sort_order' => 70,
            'permissions' => [
                'calendar.view' => [
                    'label_key' => 'permission_calendar_view',
                    'description_key' => 'permission_calendar_view_description',
                ],
            ],
        ],
        'reports' => [
            'label_key' => 'rbac_group_reports',
            'description_key' => 'rbac_group_reports_description',
            'sort_order' => 80,
            'permissions' => [
                'reports.view' => [
                    'label_key' => 'permission_reports_view',
                    'description_key' => 'permission_reports_view_description',
                ],
                'reports.transactions.view' => [
                    'label_key' => 'permission_reports_transactions_view',
                    'description_key' => 'permission_reports_transactions_view_description',
                ],
                'reports.monthly.view' => [
                    'label_key' => 'permission_reports_monthly_view',
                    'description_key' => 'permission_reports_monthly_view_description',
                ],
                'reports.income-vs-expense.view' => [
                    'label_key' => 'permission_reports_income_vs_expense_view',
                    'description_key' => 'permission_reports_income_vs_expense_view_description',
                ],
                'reports.accounts.view' => [
                    'label_key' => 'permission_reports_accounts_view',
                    'description_key' => 'permission_reports_accounts_view_description',
                ],
                'reports.categories.view' => [
                    'label_key' => 'permission_reports_categories_view',
                    'description_key' => 'permission_reports_categories_view_description',
                ],
                'reports.rollup.view' => [
                    'label_key' => 'permission_reports_rollup_view',
                    'description_key' => 'permission_reports_rollup_view_description',
                ],
                'reports.export' => [
                    'label_key' => 'permission_reports_export',
                    'description_key' => 'permission_reports_export_description',
                ],
            ],
        ],
        'settings' => [
            'label_key' => 'rbac_group_settings',
            'description_key' => 'rbac_group_settings_description',
            'sort_order' => 90,
            'permissions' => [
                'settings.view' => [
                    'label_key' => 'permission_settings_view',
                    'description_key' => 'permission_settings_view_description',
                ],
                'settings.application.update' => [
                    'label_key' => 'permission_settings_application_update',
                    'description_key' => 'permission_settings_application_update_description',
                ],
                'settings.profile.update' => [
                    'label_key' => 'permission_settings_profile_update',
                    'description_key' => 'permission_settings_profile_update_description',
                ],
                'settings.users.manage' => [
                    'label_key' => 'permission_settings_users_manage',
                    'description_key' => 'permission_settings_users_manage_description',
                ],
                'settings.roles.manage' => [
                    'label_key' => 'permission_settings_roles_manage',
                    'description_key' => 'permission_settings_roles_manage_description',
                ],
            ],
        ],
    ],
];
