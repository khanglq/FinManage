<?php

namespace Tests\Feature\Reports;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Queries\CommonCategoryReportQuery;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommonCategoryReportPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_category_report_query_requires_an_explicit_organization(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $before = \App\Models\FinanceScope::query()->count();
        foreach ([null, new \App\Models\FinanceScope(['type' => \App\Enums\FinanceScopeType::Personal])] as $scope) {
            try {
                app(CommonCategoryReportQuery::class)->handle($user, organization: $scope);
                $this->fail('A category report must require an Organization.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                $this->assertSame(404, $exception->getStatusCode());
                $this->assertSame($before, \App\Models\FinanceScope::query()->count());
            }
        }
    }

    public function test_named_organization_category_report_and_export_do_not_use_the_default_organization(): void
    {
        [$user] = $this->fixture();
        $other = app(\App\Services\Scopes\OrganizationScopeService::class)->create($user, ['name' => 'Other', 'code' => 'REPORT-OTHER']);
        $ownerRole = Role::where('finance_scope_id', $other->id)->where('name', 'organization-owner')->firstOrFail();
        $category = Category::create(['finance_scope_id' => $other->id, 'name' => 'Other category', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $other->id, 'category_id' => $category->id, 'name' => 'Other leaf']);
        RoleCategoryPermission::create(['role_id' => $ownerRole->id, 'category_id' => $category->id]);
        $account = Account::create(['finance_scope_id' => $other->id, 'name' => 'Other wallet', 'currency' => 'VND']);
        Transaction::create(['finance_scope_id' => $other->id, 'account_id' => $account->id, 'sub_category_id' => $leaf->id,
            'created_by_user_id' => $user->id, 'name' => 'Other transaction', 'amount' => 300, 'type' => 'expense',
            'status' => 'settled', 'transaction_date' => '2026-12-01']);
        $base = '/organizations/REPORT-OTHER/reports';
        $this->actingAs($user)->get($base.'/categories?scope=global_only')->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->component('Reports/Categories')
                ->has('rows', 1)->where('rows.0.category', 'Other category')->where('rows.0.expense_total', '300.000')
                ->where('reportBasePath', $base));
        $csv = $this->get($base.'/export/categories?scope=global_only')->assertOk()->streamedContent();
        $this->assertStringContainsString('Other category', $csv);
        $this->assertStringNotContainsString('Common leaf', $csv);
        $this->get($base.'/categories?scope=project_only')->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->has('rows', 0));
        $other->update(['status' => 'archived']);
        $this->get($base.'/categories?scope=global_only')->assertOk();
        $ownerRole->revokePermissionTo('reports.categories.view');
        $this->get($base.'/categories')->assertForbidden();
        $this->get($base.'/export/categories')->assertForbidden();
    }

    public function test_report_only_permission_does_not_disclose_transaction_details(): void
    {
        [$user, $project, $orgRole, $projectRole] = $this->fixture();
        $report = app(CommonCategoryReportQuery::class)->handle($user, organization: app(DefaultOrganizationScopeService::class)->getOrCreate());
        $this->assertSame(2, $report['totals']['transactions_count']);
        $this->assertSame([], $report['rows'][0]['transactions']->all());
        $this->assertSame([], $report['rows'][0]['projects']->all());

        $orgRole->givePermissionTo('transactions.view');
        $projectRole->givePermissionTo('transactions.view');
        $report = app(CommonCategoryReportQuery::class)->handle($user, organization: app(DefaultOrganizationScopeService::class)->getOrCreate());
        $this->assertCount(2, $report['rows'][0]['transactions']);
    }

    public function test_revoked_project_membership_removes_project_from_report(): void
    {
        [$user, $project] = $this->fixture();
        FinanceScopeMember::query()->where('finance_scope_id', $project->finance_scope_id)
            ->where('user_id', $user->id)->update(['status' => 'inactive']);
        $report = app(CommonCategoryReportQuery::class)->handle($user, 'project_only', app(DefaultOrganizationScopeService::class)->getOrCreate());
        $this->assertSame(0, $report['totals']['transactions_count']);
    }

    public function test_category_export_rechecks_project_membership_when_streaming(): void
    {
        [$user, $project, $orgRole] = $this->fixture();
        $orgRole->givePermissionTo('reports.export');
        $response = $this->actingAs($user)
            ->get('/organizations/default-organization/reports/export/categories?scope=project_only')
            ->assertOk();

        FinanceScopeMember::query()->where('finance_scope_id', $project->finance_scope_id)
            ->where('user_id', $user->id)->update(['status' => 'inactive']);

        $this->assertStringNotContainsString('100.000', $response->streamedContent());
    }

    public function test_category_export_rejects_inactive_user_when_streaming(): void
    {
        [$user, , $orgRole] = $this->fixture();
        $orgRole->givePermissionTo('reports.export');
        $response = $this->actingAs($user)
            ->get('/organizations/default-organization/reports/export/categories?scope=project_only')
            ->assertOk();

        $user->update(['status' => 'inactive']);

        $bufferLevel = ob_get_level();
        try {
            $response->streamedContent();
            $this->fail('An inactive user must not receive the export.');
        } catch (\Illuminate\Routing\Exceptions\StreamedResponseException $exception) {
            $this->assertInstanceOf(\Symfony\Component\HttpKernel\Exception\HttpException::class, $exception->getInnerException());
        } finally {
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }
        }
    }

    public function test_other_organization_project_is_not_in_default_organization_report(): void
    {
        [$user, $project, , $projectRole] = $this->fixture();
        $other = \App\Models\FinanceScope::create(['type' => 'organization', 'name' => 'Other Org', 'code' => 'OTHER-ORG',
            'owner_user_id' => $user->id, 'created_by_user_id' => $user->id, 'status' => 'active']);
        $project->financeScope->update(['parent_scope_id' => $other->id]);
        $category = Category::create(['finance_scope_id' => $other->id, 'name' => 'Other category', 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $other->id, 'category_id' => $category->id, 'name' => 'Other leaf', 'is_active' => true]);
        RoleCategoryPermission::create(['role_id' => $projectRole->id, 'sub_category_id' => $leaf->id]);

        $report = app(CommonCategoryReportQuery::class)->handle($user, 'project_only', app(DefaultOrganizationScopeService::class)->getOrCreate());
        $this->assertSame(0, $report['totals']['transactions_count']);
    }

    public function test_project_override_and_mapping_control_report_classification(): void
    {
        [$user, $project] = $this->fixture();
        $org = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $category = Category::create(['finance_scope_id' => $org->id, 'name' => 'Override category', 'type' => 'expense', 'is_active' => true]);
        $target = SubCategory::create(['finance_scope_id' => $org->id, 'category_id' => $category->id, 'name' => 'Override leaf', 'is_active' => true]);
        $projectTransaction = Transaction::query()->where('project_id', $project->id)->firstOrFail();
        app(\App\Services\Reports\TransactionCategoryOverrideService::class)->setOverride($projectTransaction, $org, $target, $user);

        $report = app(CommonCategoryReportQuery::class)->handle($user, organization: $org);
        $this->assertSame(2, $report['totals']['transactions_count']);
        $this->assertSame(1, $report['rows']->firstWhere('sub_category_id', $target->id)['project_transactions_count']);
        $this->assertSame(1, $report['rows']->firstWhere('sub_category_id', $target->id)['transactions_count']);
    }

    public function test_report_respects_mapping_effective_date_and_source_filter(): void
    {
        [$user] = $this->fixture();
        $mapping = \App\Models\FinanceCategoryMapping::query()->firstOrFail();
        app(\App\Services\Reports\CategoryMappingService::class)->updateMapping(
            $mapping, $mapping->targetSubCategory, $user, ['effective_from' => '2026-12-01'],
        );
        $query = app(CommonCategoryReportQuery::class);
        $org = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $all = $query->handle($user, organization: $org);
        $this->assertSame(2, $all['totals']['transactions_count']);
        $this->assertSame(1, $all['rows']->firstWhere('is_unmapped', true)['project_transactions_count']);
        $this->assertSame(1, $query->handle($user, 'global_only', $org)['totals']['transactions_count']);
        $project = $query->handle($user, 'project_only', $org);
        $this->assertSame(1, $project['totals']['transactions_count']);
        $this->assertTrue($project['rows'][0]['is_unmapped']);
    }

    private function fixture(): array
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $org = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $user->id, 'name' => 'Project', 'code' => 'PRIVACY-PROJECT', 'is_active' => true]);
        $project->financeScope->update(['parent_scope_id' => $org->id]);
        $commonCategory = Category::create(['finance_scope_id' => $org->id, 'name' => 'Common', 'type' => 'expense', 'is_active' => true]);
        $common = SubCategory::create(['finance_scope_id' => $org->id, 'category_id' => $commonCategory->id, 'name' => 'Common leaf', 'is_active' => true]);
        $localCategory = Category::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id, 'name' => 'Local', 'type' => 'expense', 'is_active' => true]);
        $local = SubCategory::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id, 'category_id' => $localCategory->id, 'name' => 'Local leaf', 'is_active' => true]);
        app(\App\Services\Reports\CategoryMappingService::class)->createMapping($local, $org, $common, $user);
        foreach ([$org, $project->financeScope] as $scope) {
            FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $user->id, 'status' => 'active']);
        }
        $orgRole = Role::create(['finance_scope_id' => $org->id, 'name' => 'privacy-org', 'slug' => 'privacy-org', 'guard_name' => 'web']);
        $projectRole = Role::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id, 'name' => 'privacy-project', 'slug' => 'privacy-project', 'guard_name' => 'web']);
        foreach ([$orgRole, $projectRole] as $role) $role->givePermissionTo('reports.categories.view');
        $permissions = app(PermissionProvider::class);
        $permissions->assignRole($user, $org, $orgRole->id);
        $permissions->assignRole($user, $project->financeScope, $projectRole->id);
        foreach ([[$orgRole, $common], [$projectRole, $common], [$projectRole, $local]] as [$role, $leaf]) {
            RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $leaf->id]);
        }
        foreach ([[$org, null], [$project->financeScope, $project]] as [$scope, $ownerProject]) {
            $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'project_id' => $ownerProject?->id, 'name' => 'Wallet', 'currency' => 'VND', 'opening_balance' => '0']);
            Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'project_id' => $ownerProject?->id,
                'account_id' => $account->id, 'sub_category_id' => $ownerProject ? $local->id : $common->id,
                'global_sub_category_id' => $common->id, 'project_sub_category_id' => $ownerProject ? $local->id : null,
                'name' => 'Private transaction', 'type' => 'expense', 'status' => 'settled', 'amount' => '100', 'transaction_date' => '2026-11-30']);
        }
        return [$user, $project, $orgRole, $projectRole];
    }
}
