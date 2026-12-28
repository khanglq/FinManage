<?php

namespace Tests\Feature\Ui;

use App\Enums\FinanceScopeType;
use App\Services\Scopes\OrganizationScopeService;
use App\Models\Project;
use App\Models\FinanceScopeMember;
use App\Models\User;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrganizationWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_portfolio_shows_only_authorized_project_financial_summary(): void
    {
        $user = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $organization = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $this->grantDefaultOrganization($user, $organization);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $user->id, 'name' => 'Portfolio finance', 'code' => 'PORTFOLIO-FINANCE']);
        FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);
        $role = \App\Models\Role::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id,
            'name' => 'portfolio-project-role', 'guard_name' => 'web']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $project->financeScope, $role->id);
        $account = \App\Models\Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $project->finance_scope_id,
            'project_id' => $project->id, 'name' => 'Portfolio wallet', 'currency' => 'VND', 'opening_balance' => '0']);
        foreach (['allowed', 'hidden'] as $name) {
            $category = \App\Models\Category::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id,
                'name' => $name, 'type' => 'expense']);
            $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id,
                'category_id' => $category->id, 'name' => $name.' leaf', 'depth' => 1, 'path' => '/pending/']);
            $leaf->update(['path' => '/'.$leaf->id.'/']);
            if ($name === 'allowed') {
                $allowed = $leaf;
                \App\Models\RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $leaf->id]);
            }
            \App\Models\Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $project->finance_scope_id,
                'project_id' => $project->id, 'account_id' => $account->id, 'sub_category_id' => $leaf->id,
                'type' => 'expense', 'status' => 'settled', 'name' => $name, 'amount' => $name === 'allowed' ? '40' : '999',
                'transaction_date' => '2026-07-01']);
        }
        $url = '/organizations/'.$organization->code.'/projects';
        $this->actingAs($user)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('projects.0.finance', null));
        $role->givePermissionTo('reports.categories.view');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($user->fresh())->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('projects.0.finance.currency', 'VND')->where('projects.0.finance.income', '0.000')
            ->where('projects.0.finance.expense', '40.000')->where('projects.0.finance.net', '-40.000')
            ->where('projects.0.coverage.total', 1)->where('projects.0.coverage.mapped', 0));
        $targetCategory = \App\Models\Category::create(['finance_scope_id' => $organization->id, 'name' => 'Target', 'type' => 'expense']);
        $target = \App\Models\SubCategory::create(['finance_scope_id' => $organization->id, 'category_id' => $targetCategory->id,
            'name' => 'Target leaf', 'depth' => 1, 'path' => '/pending/']);
        $target->update(['path' => '/'.$target->id.'/']);
        $mapping = \App\Models\FinanceCategoryMapping::create(['source_sub_category_id' => $allowed->id,
            'target_scope_id' => $organization->id, 'target_sub_category_id' => $target->id, 'mapping_type' => 'default',
            'allocation_percent' => 100, 'priority' => 0, 'effective_from' => '2000-01-01', 'created_by_user_id' => $user->id]);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('projects.0.coverage.mapped', 1));
        $mapping->update(['effective_to' => '2001-01-01']);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('projects.0.coverage.mapped', 0));
        \Illuminate\Support\Facades\DB::table('transactions')->where('finance_scope_id', $project->finance_scope_id)
            ->where('sub_category_id', $allowed->id)->update(['currency_snapshot' => null]);
        \Illuminate\Support\Facades\DB::table('accounts')->where('id', $account->id)->update(['currency' => null]);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('projects.0.finance', null));
        $role->revokePermissionTo('reports.categories.view');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($user->fresh())->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('projects.0.finance', null)->where('projects.0.coverage', null));
    }

    public function test_system_admin_without_organization_membership_cannot_view_its_portfolio(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $organization = app(OrganizationScopeService::class)->create($owner, ['name' => 'Private organization', 'code' => 'PORTFOLIO-PRIVATE']);
        $admin = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $this->actingAs($admin)->get('/organizations/'.$organization->code)->assertNotFound();
        $this->get('/organizations/'.$organization->code.'/projects')->assertNotFound();
    }

    public function test_removed_organization_member_with_stale_role_cannot_view_its_portfolio(): void
    {
        $user = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $organization = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $this->grantDefaultOrganization($user, $organization);
        FinanceScopeMember::query()->where('finance_scope_id', $organization->id)->where('user_id', $user->id)->update(['status' => 'removed']);
        $this->actingAs($user)->get('/organizations/default-organization')->assertNotFound();
        $this->get('/organizations/default-organization/projects')->assertNotFound();
    }

    public function test_organization_portfolio_lists_only_its_projects_and_respects_project_entry_permission(): void
    {
        $user = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $user->id, 'name' => 'Portfolio project', 'code' => 'PORTFOLIO-ONE',
        ]);
        $organization = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $this->grantDefaultOrganization($user, $organization);
        $other = app(OrganizationScopeService::class)->create($user, ['name' => 'Other', 'code' => 'OTHER-PORTFOLIO']);
        $otherScope = \App\Models\FinanceScope::create(['type' => FinanceScopeType::Project, 'parent_scope_id' => $other->id,
            'owner_user_id' => $user->id, 'created_by_user_id' => $user->id, 'name' => 'Other project', 'code' => 'OTHER-PROJECT', 'status' => 'active']);
        Project::create(['finance_scope_id' => $otherScope->id, 'created_by_user_id' => $user->id, 'name' => 'Other project', 'code' => 'OTHER-PROJECT', 'status' => 'active']);

        $this->actingAs($user)->get('/organizations/default-organization/projects')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Organizations/ProjectPortfolio')
                ->has('projects', 1)->where('projects.0.id', $project->id)
                ->where('projects.0.entry_url', null)->where('projects.0.owner', null)->where('can_view_owners', false));

        \App\Models\Role::where('finance_scope_id', $organization->id)->where('name', 'workspace-org-reader')->firstOrFail()
            ->givePermissionTo('organizations.members.manage');
        $this->get('/organizations/default-organization/projects')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can_view_owners', true)
                ->where('projects.0.owner.id', $user->id)->where('projects.0.owner.name', $user->name));
        $this->actingAs(User::factory()->create(['status' => 'active']))
            ->get('/organizations/default-organization/projects')->assertNotFound();
    }

    public function test_project_portfolio_only_links_to_an_entry_authorized_for_that_project(): void
    {
        $user = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $user->id, 'name' => 'Scoped project', 'code' => 'SCOPED-ENTRY',
        ]);
        $organization = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $this->grantDefaultOrganization($user, $organization);

        $this->actingAs($user)->get('/organizations/default-organization')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('projects.0.entry_url', null));

        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);
        $role = \App\Models\Role::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id, 'name' => 'project-transaction-reader', 'guard_name' => 'web']);
        $role->givePermissionTo('transactions.view');
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $project->financeScope, $role->id);

        $this->get('/organizations/default-organization')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('projects.0.entry_url', '/projects/SCOPED-ENTRY/transactions'));
        $this->get('/projects/SCOPED-ENTRY/transactions')->assertOk();
    }

    public function test_default_organization_route_keeps_its_scope_when_another_sorts_first(): void
    {
        $user = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $defaultOrganization = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $this->grantDefaultOrganization($user, $defaultOrganization);
        $otherOrganization = app(OrganizationScopeService::class)->create($user, [
            'name' => 'AAA First Organization',
            'code' => 'aaa-first',
        ]);

        $this->actingAs($user)
            ->get('/organizations/default-organization/transactions')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Organizations/Transactions')
                ->where('activeScope.kind', FinanceScopeType::Organization->value)
                ->where('activeScope.id', $defaultOrganization->id));

        $this->get("/organizations/{$otherOrganization->code}/transactions")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Organizations/Transactions')
                ->where('activeScope.id', $otherOrganization->id));

        $this->get('/transactions')
            ->assertNotFound();
    }

    public function test_organization_overview_renders_scope_aware_workspace_shell(): void
    {
        $user = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $user->id,
            'name' => 'CRM Project',
            'code' => 'CRM',
        ]);
        $organization = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $this->grantDefaultOrganization($user, $organization);

        $this->actingAs($user)
            ->get('/organizations/default-organization')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Organizations/Show')
                ->where('activeScope.kind', FinanceScopeType::Organization->value)
                ->where('activeScope.capabilities', fn ($permissions) => collect($permissions)->contains('projects.view'))
                ->where('organization.id', $organization->id)
                ->where('summary.project_total', 1)
                ->where('summary.active_project_total', 1)
                ->where('projects.0.id', $project->id)
                ->where('shortcuts.category_mappings', '/organizations/default-organization/category-mappings')
                ->where('shortcuts.roll_up_report', '/organizations/default-organization/roll-up-report'));
    }

    public function test_named_organization_overview_uses_route_derived_scope(): void
    {
        $user = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $organization = app(OrganizationScopeService::class)->create($user, [
            'name' => 'Acme Organization',
            'code' => 'ACME',
        ]);

        $this->actingAs($user)
            ->get("/organizations/{$organization->code}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Organizations/Show')
                ->where('activeScope.kind', FinanceScopeType::Organization->value)
                ->where('activeScope.id', $organization->id)
                ->where('activeScope.name', 'Acme Organization')
                ->where('organization.id', $organization->id)
                ->where('summary.project_total', 0)
                ->where('shortcuts.category_mappings', "/organizations/{$organization->code}/category-mappings")
                ->where('shortcuts.roll_up_report', "/organizations/{$organization->code}/roll-up-report"));
    }

    private function grantDefaultOrganization(User $user, \App\Models\FinanceScope $organization): void
    {
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
        $role = \App\Models\Role::create(['finance_scope_id' => $organization->id, 'name' => 'workspace-org-reader', 'guard_name' => 'web']);
        $role->givePermissionTo(['projects.view', 'transactions.view']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $organization, $role->id);
    }
}
