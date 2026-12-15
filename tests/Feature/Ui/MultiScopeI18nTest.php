<?php

namespace Tests\Feature\Ui;

use Tests\TestCase;

class MultiScopeI18nTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function multiScopeUiTranslationKeyProvider(): array
    {
        return [
            'current workspace' => ['current_workspace'],
            'upcoming transactions' => ['upcoming_transactions'],
            'team workspace' => ['team_workspace'],
            'team members' => ['team_members'],
            'scope group personal' => ['scope_group_personal'],
            'scope group organizations' => ['scope_group_organizations'],
            'scope group projects' => ['scope_group_projects'],
            'scope group teams' => ['scope_group_teams'],
            'scope group admin' => ['scope_group_admin'],
            'scope type personal' => ['scope_type_personal'],
            'scope type organization' => ['scope_type_organization'],
            'scope type project' => ['scope_type_project'],
            'scope type team' => ['scope_type_team'],
            'scope type admin' => ['scope_type_admin'],
            'scope type generic' => ['scope_type_generic'],
            'workspace switching' => ['workspace_switching'],
            'team workspaces' => ['team_workspaces'],
            'project workspaces' => ['project_workspaces'],
            'all team workspaces' => ['all_team_workspaces'],
            'all project workspaces' => ['all_project_workspaces'],
            'project workspace' => ['project_workspace'],
            'scope actions' => ['scope_actions'],
            'parent scope' => ['parent_scope'],
            'role' => ['role'],
            'context' => ['context'],
            'system context' => ['system_context'],
            'personal workspace context' => ['personal_workspace_context'],
            'create workspace' => ['create_workspace'],
            'create organization workspace' => ['create_organization_workspace'],
            'create project workspace' => ['create_project_workspace'],
            'create team workspace' => ['create_team_workspace'],
            'personal search placeholder' => ['app_search_personal_placeholder'],
            'project search placeholder' => ['app_search_project_placeholder'],
            'team search placeholder' => ['app_search_team_placeholder'],
            'organization search placeholder' => ['app_search_organization_placeholder'],
            'members' => ['members'],
            'code' => ['code'],
            'organization workspace subtitle' => ['organization_workspace_subtitle'],
            'organization workspace' => ['organization_workspace'],
            'organization overview' => ['organization_overview'],
            'organization projects' => ['organization_projects'],
            'organization projects subtitle' => ['organization_projects_subtitle'],
            'organization shortcuts' => ['organization_shortcuts'],
            'organization shortcuts subtitle' => ['organization_shortcuts_subtitle'],
            'organization direct finance' => ['organization_direct_finance'],
            'organization direct finance unavailable' => ['organization_direct_finance_unavailable'],
            'organization transactions' => ['organization_transactions'],
            'organization accounts' => ['organization_accounts'],
            'organization categories' => ['organization_categories'],
            'organization members' => ['organization_members'],
            'organization roles' => ['organization_roles'],
            'organization settings' => ['organization_settings'],
            'active projects' => ['active_projects'],
            'category mapping total' => ['category_mapping_total'],
            'open category mapping' => ['open_category_mapping'],
            'open rollup report' => ['open_rollup_report'],
            'empty organization projects' => ['empty_organization_projects'],
            'team balance' => ['team_balance'],
            'team transaction total' => ['team_transaction_total'],
            'pending contributions' => ['pending_contributions'],
            'open settlements' => ['open_settlements'],
            'team operational shortcuts' => ['team_operational_shortcuts'],
            'team operational shortcuts subtitle' => ['team_operational_shortcuts_subtitle'],
            'project operational shortcuts' => ['project_operational_shortcuts'],
            'project operational shortcuts subtitle' => ['project_operational_shortcuts_subtitle'],
            'project lifecycle' => ['project_lifecycle'],
            'project schedule' => ['project_schedule'],
            'project status active' => ['project_status_active'],
            'project status paused' => ['project_status_paused'],
            'project status completed' => ['project_status_completed'],
            'project status archived' => ['project_status_archived'],
            'project mapping status' => ['project_mapping_status'],
            'project settings' => ['project_settings'],
            'team splits' => ['team_splits'],
            'team roles' => ['team_roles'],
            'team settings' => ['team_settings'],
            'admin console' => ['admin_console'],
            'admin console subtitle' => ['admin_console_subtitle'],
            'admin operational shortcuts' => ['admin_operational_shortcuts'],
            'admin operational shortcuts subtitle' => ['admin_operational_shortcuts_subtitle'],
            'admin overview' => ['admin_overview'],
            'admin scopes' => ['admin_scopes'],
            'admin invitations' => ['admin_invitations'],
            'admin data quality' => ['admin_data_quality'],
            'admin audit log' => ['admin_audit_log'],
            'system settings' => ['system_settings'],
            'active users' => ['active_users'],
            'setting total' => ['setting_total'],
            'personal calendar upcoming' => ['personal_calendar_upcoming'],
            'personal team payments' => ['personal_team_payments'],
            'module status not enabled' => ['module_status_not_enabled'],
            'module status planned' => ['module_status_planned'],
            'module status available elsewhere' => ['module_status_available_elsewhere'],
            'admin search placeholder' => ['app_search_admin_placeholder'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('multiScopeUiTranslationKeyProvider')]
    public function test_multi_scope_ui_keys_exist_in_all_supported_languages(string $key): void
    {
        foreach (['en', 'vi'] as $locale) {
            $translations = require resource_path("lang/{$locale}/lang.php");

            $this->assertArrayHasKey($key, $translations, "{$key} missing in {$locale}");
            $this->assertNotSame('', trim((string) $translations[$key]), "{$key} empty in {$locale}");
        }
    }
}
