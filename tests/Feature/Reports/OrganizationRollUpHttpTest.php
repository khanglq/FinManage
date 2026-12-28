<?php

namespace Tests\Feature\Reports;

use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Reports\CategoryMappingService;
use App\Services\Scopes\OrganizationScopeService;
use App\Contracts\Auth\PermissionProvider;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrganizationRollUpHttpTest extends TestCase
{
    use RefreshDatabase;

    public function test_mapping_date_resolution_enforces_org_permission_version_and_valid_choice(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $user->id, 'name' => 'DST Map Project', 'code' => 'DST-MAP-PROJECT']);
        $org = $project->financeScope->parent;
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $org->id)->update(['business_timezone' => 'America/Havana']);
        $source = $this->subCategory('DST source', $project);
        $target = $this->subCategory('DST target', scope: $org);
        $this->grantMappingAccess($user, $org, $project, $source);
        $base = '/organizations/default-organization/category-mappings';
        $query = http_build_query(['scope_settings_version' => 0, 'date' => '2020-11-01', 'time' => '00:00:00']);
        $this->actingAs($user)->getJson($base.'/date-resolution?'.$query)->assertOk()->assertJsonCount(2, 'candidates');
        $this->getJson($base.'/date-resolution?'.str_replace('scope_settings_version=0', 'scope_settings_version=99', $query))
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $payload = ['source_sub_category_id' => $source->id, 'target_sub_category_id' => $target->id,
            'effective_from' => '2020-11-01', 'scope_settings_version' => 0,
            'date_resolutions' => ['effective_from' => ['time' => '00:00:00', 'offset_seconds' => -10000]]];
        $this->postJson($base, $payload)->assertUnprocessable()->assertJsonValidationErrors('effective_from');
        $this->assertDatabaseCount('finance_category_mappings', 0);
        $payload['date_resolutions']['effective_from']['offset_seconds'] = -18000;
        $this->postJson($base, $payload)->assertRedirect();
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'finance_category_mapping',
            'field_key' => 'effective_from', 'instant_utc' => '2020-11-01 05:00:00.000000']);
        $this->actingAs(User::factory()->create(['status' => 'active']))->getJson($base.'/date-resolution?'.$query)->assertNotFound();
    }

    public function test_rollup_requires_its_explicit_organization_permission(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $viewer = User::factory()->create(['status' => 'active']);
        $organization = app(OrganizationScopeService::class)->create($owner, ['name' => 'Access Org', 'code' => 'ACCESS-ORG']);
        $role = Role::create(['finance_scope_id' => $organization->id, 'name' => 'legacy-reader', 'slug' => 'legacy-reader', 'guard_name' => 'web']);
        $role->givePermissionTo(['projects.view', 'reports.categories.view']);
        app(PermissionProvider::class)->assignRole($viewer, $organization, $role->id);
        FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $viewer->id, 'status' => 'active']);

        $this->actingAs($viewer)->get('/organizations/ACCESS-ORG/roll-up-report')->assertForbidden();
        $role->givePermissionTo('reports.rollup.view');
        $this->get('/organizations/ACCESS-ORG/roll-up-report')->assertOk();
        $this->get('/organization/roll-up-report')->assertNotFound();
    }

    public function test_rollup_only_organization_member_cannot_see_project_finances(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $manager = User::factory()->create(['status' => 'active']);
        $organization = app(OrganizationScopeService::class)->create($owner, ['name' => 'Summary Org', 'code' => 'SUMMARY-ORG']);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Child project', 'code' => 'SUMMARY-PROJECT']);
        $project->financeScope->update(['parent_scope_id' => $organization->id]);
        $category = $this->subCategory('Private project category', $project);
        $account = Account::create(['created_by_user_id' => $owner->id, 'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id, 'name' => 'Project wallet', 'currency' => 'VND']);
        $transaction = Transaction::recordForCurrency('VND', [
            'created_by_user_id' => $owner->id, 'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id,
            'account_id' => $account->id, 'sub_category_id' => $category->id, 'project_sub_category_id' => $category->id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Private receipt', 'amount' => '300000', 'transaction_date' => '2026-12-02',
        ]);
        $role = Role::create(['finance_scope_id' => $organization->id, 'name' => 'rollup-only', 'slug' => 'rollup-only', 'guard_name' => 'web']);
        $role->givePermissionTo('reports.rollup.view');
        app(PermissionProvider::class)->assignRole($manager, $organization, $role->id);
        FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $manager->id, 'status' => 'active']);
        $this->actingAs($manager)->get('/organizations/SUMMARY-ORG/roll-up-report')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('report.totals_by_currency.VND.expense_total', '0.000')
                ->where('report.totals.transactions_count', 0)
                ->where('report.rows', []));
        $this->get('/projects/SUMMARY-PROJECT/transactions/'.$transaction->id.'/receipt')->assertNotFound();
    }

    public function test_organization_mapping_page_can_create_mapping_and_rollup_page_reads_it(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $user->id,
            'name' => 'Project CRM',
            'code' => 'CRM',
        ]);
        $organization = $project->financeScope->parent;
        $source = $this->subCategory('Freelancer', $project);
        $target = $this->subCategory('Human Resources', scope: $organization);
        $this->grantMappingAccess($user, $organization, $project, $source);
        $account = Account::create([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'Project Wallet',
        ]);
        Transaction::create([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'account_id' => $account->id,
            'sub_category_id' => $source->id,
            'project_sub_category_id' => $source->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Freelancer invoice',
            'amount' => '100.000',
            'transaction_date' => '2026-07-10',
        ]);

        $this->actingAs($user)
            ->get('/organizations/default-organization/category-mappings')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Organizations/CategoryMappings')
                ->where('organization.id', $organization->id)
                ->where('projects.0.id', $project->id)
                ->where('target_sub_categories.0.id', $target->id));

        $this->actingAs($user)
            ->post('/organizations/default-organization/category-mappings', [
                'source_sub_category_id' => $source->id,
                'target_sub_category_id' => $target->id,
                'effective_from' => '2026-07-01',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('finance_category_mappings', [
            'source_sub_category_id' => $source->id,
            'target_scope_id' => $organization->id,
            'target_sub_category_id' => $target->id,
        ]);

        $this->actingAs($user)
            ->get('/organizations/default-organization/roll-up-report?date_from=2026-07-01&date_to=2026-07-31')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Organizations/RollUpReport')
                ->where('report.rows.0.sub_category', 'Human Resources')
                ->where('report.rows.0.expense_total', '100.000')
                ->where('report.totals.transactions_count', 1));

        $mapping = \App\Models\FinanceCategoryMapping::query()->where('source_sub_category_id', $source->id)->firstOrFail();
        $this->put("/organizations/default-organization/category-mappings/{$mapping->id}", [
            'target_sub_category_id' => $target->id, 'effective_from' => '2026-07-02',
        ])->assertRedirect();
        $this->assertDatabaseHas('finance_category_mappings', ['id' => $mapping->id, 'effective_from' => '2026-07-02 00:00:00']);
        $this->delete("/organizations/default-organization/category-mappings/{$mapping->id}")->assertRedirect();
        $this->assertDatabaseMissing('finance_category_mappings', ['id' => $mapping->id]);
    }

    public function test_rollup_page_can_override_and_clear_transaction_category(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $project = \Tests\Support\ProjectFixture::create([
            'created_by_user_id' => $user->id,
            'name' => 'Project CRM',
            'code' => 'CRM',
        ]);
        $organization = $project->financeScope->parent;
        $source = $this->subCategory('Freelancer', $project);
        $defaultTarget = $this->subCategory('Human Resources', scope: $organization);
        $overrideTarget = $this->subCategory('Marketing', scope: $organization);
        $this->grantMappingAccess($user, $organization, $project, $source);
        $account = Account::create([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'name' => 'Project Wallet',
        ]);
        $transaction = Transaction::create([
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'account_id' => $account->id,
            'sub_category_id' => $source->id,
            'project_sub_category_id' => $source->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Freelancer invoice',
            'amount' => '100.000',
            'transaction_date' => '2026-07-10',
        ]);
        app(CategoryMappingService::class)->createMapping($source, $organization, $defaultTarget, $user);

        $this->actingAs($user)
            ->post('/organizations/default-organization/transaction-category-overrides', [
                'transaction_id' => $transaction->id,
                'target_sub_category_id' => $overrideTarget->id,
            ])
            ->assertRedirect();

        $this->actingAs($user)
            ->get('/organizations/default-organization/roll-up-report')
            ->assertInertia(fn (Assert $page) => $page
                ->where('report.rows.0.sub_category', 'Marketing')
                ->where('report.rows.0.transactions.0.resolution', 'override'));

        $this->actingAs($user)
            ->delete("/organizations/default-organization/transaction-category-overrides/{$transaction->id}")
            ->assertRedirect();

        $this->actingAs($user)
            ->get('/organizations/default-organization/roll-up-report')
            ->assertInertia(fn (Assert $page) => $page
                ->where('report.rows.0.sub_category', 'Human Resources')
                ->where('report.rows.0.transactions.0.resolution', 'mapping'));
    }

    private function subCategory(string $name, ?Project $project = null, mixed $scope = null): SubCategory
    {
        $category = Category::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $scope?->id ?? $project?->finance_scope_id,
            'name' => "{$name} Category",
            'type' => 'expense',
            'is_active' => true,
        ]);
        $subCategory = SubCategory::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $scope?->id ?? $project?->finance_scope_id,
            'category_id' => $category->id,
            'name' => $name,
            'depth' => 1,
            'path' => '/pending/',
            'is_active' => true,
        ]);
        $subCategory->update(['path' => "/{$subCategory->id}/"]);

        return $subCategory;
    }

    private function grantMappingAccess(User $user, \App\Models\FinanceScope $organization, Project $project, SubCategory $source): void
    {
        $orgRole = Role::create(['finance_scope_id' => $organization->id, 'name' => 'org-mapper', 'slug' => 'org-mapper', 'guard_name' => 'web']);
        $orgRole->givePermissionTo(['projects.view', 'categories.update', 'reports.rollup.view']);
        FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($user, $organization, $orgRole->id);
        $projectRole = Role::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id,
            'name' => 'project-mapper', 'slug' => 'project-mapper', 'guard_name' => 'web']);
        $projectRole->givePermissionTo(['reports.categories.view', 'transactions.view']);
        FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($user, $project->financeScope, $projectRole->id);
        \App\Models\RoleCategoryPermission::create(['role_id' => $projectRole->id, 'sub_category_id' => $source->id]);
    }
}
