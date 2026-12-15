<?php

namespace Tests\Feature\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\OrganizationScopeService;
use App\Services\Scopes\WorkspaceEntryResolver;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OrganizationAggregateReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_unscoped_report_routes_are_retired_for_authorized_members(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create(['finance_scope_id' => $organization->id, 'name' => 'old-report-reader', 'guard_name' => 'web']);
        $role->givePermissionTo(['reports.view', 'reports.transactions.view', 'reports.monthly.view', 'reports.export']);
        FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($user, $organization, $role->id);
        foreach (['/reports', '/reports/transactions', '/reports/monthly', '/reports/export/monthly', '/reports/allreports'] as $path) {
            $this->actingAs($user)->get($path)->assertNotFound();
        }
    }

    public function test_aggregate_reports_and_exports_use_selected_scope_and_current_category_grants(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $reader = User::factory()->create(['status' => 'active']);
        $service = app(OrganizationScopeService::class);
        $org = $service->create($owner, ['name' => 'Report', 'code' => 'REPORT-ONE']);
        $other = $service->create($owner, ['name' => 'Other', 'code' => 'REPORT-TWO']);
        $role = Role::create(['finance_scope_id' => $org->id, 'name' => 'report-reader', 'guard_name' => 'web']);
        $role->givePermissionTo(['reports.view', 'reports.monthly.view', 'reports.income-vs-expense.view', 'reports.transactions.view', 'reports.export']);
        FinanceScopeMember::create(['finance_scope_id' => $org->id, 'user_id' => $reader->id, 'status' => 'active']);
        app(PermissionProvider::class)->assignRole($reader, $org, $role->id);

        foreach ([[$org, 'Allowed', 100], [$org, 'Hidden', 900], [$other, 'Other scope', 800]] as [$scope, $name, $amount]) {
            $account = Account::create(['finance_scope_id' => $scope->id, 'name' => $name, 'currency' => 'VND']);
            $category = Category::create(['finance_scope_id' => $scope->id, 'name' => $name, 'type' => 'expense']);
            $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => $name]);
            if ($name === 'Allowed') RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
            Transaction::create(['finance_scope_id' => $scope->id, 'account_id' => $account->id, 'sub_category_id' => $leaf->id,
                'created_by_user_id' => $owner->id, 'name' => $name, 'amount' => $amount, 'currency_snapshot' => 'VND',
                'type' => 'expense', 'status' => 'settled', 'transaction_date' => '2026-12-01']);
        }

        $base = '/organizations/REPORT-ONE/reports';
        $this->actingAs($reader)->get($base)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Reports/Index')->has('reports', 7)->where('reports.0.href', $base.'/transactions')
            ->where('reportBasePath', $base));
        $this->actingAs($reader)->get($base.'/monthly?year=2026')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Reports/Monthly')->has('rows', 1)->where('rows.0.category', 'Allowed')->where('rows.0.total', '100.000')
            ->where('reportBasePath', $base));
        $this->get($base.'/income-vs-expense?year=2026')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Reports/IncomeVsExpense')->where('months.11.expense', '100.000')->where('reportBasePath', $base));
        $this->get($base.'/expense?type=income')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Reports/Transactions')->has('items.data', 1)->where('items.data.0.name', 'Allowed')
            ->where('filters.type', 'expense')->where('reportBasePath', $base)
            ->where('transactionBasePath', '/organizations/REPORT-ONE/transactions'));
        $detailCsv = $this->get($base.'/export/expense?type=income')->assertOk()->streamedContent();
        $this->assertStringContainsString('Allowed', $detailCsv);
        $this->assertStringNotContainsString('Hidden', $detailCsv);
        $this->assertStringNotContainsString('Other scope', $detailCsv);
        $csv = $this->get($base.'/export/monthly?year=2026')->assertOk()->streamedContent();
        $this->assertStringContainsString('Allowed', $csv);
        $this->assertStringNotContainsString('Hidden', $csv);
        $this->assertStringNotContainsString('Other scope', $csv);
        $comparisonCsv = $this->get($base.'/export/income-vs-expense?year=2026')->assertOk()->streamedContent();
        $this->assertStringContainsString('100.000', $comparisonCsv);
        $this->assertStringNotContainsString('900.000', $comparisonCsv);
        $this->get('/organizations/REPORT-TWO/reports/monthly')->assertNotFound();
        $this->assertSame($base.'/transactions', app(WorkspaceEntryResolver::class)->organization($reader, $org));
        $role->revokePermissionTo('reports.transactions.view');
        $this->assertSame($base.'/monthly', app(WorkspaceEntryResolver::class)->organization($reader, $org));
        $this->get($base.'/expense')->assertForbidden();
        $this->get($base.'/export/expense')->assertForbidden();
        $org->update(['status' => 'archived']);
        $this->get($base.'/monthly?year=2026')->assertOk();
        $role->revokePermissionTo('reports.export');
        $this->get($base.'/export/monthly?year=2026')->assertForbidden();
        $role->givePermissionTo('reports.export');
        $role->revokePermissionTo('reports.monthly.view');
        $this->get($base.'/monthly?year=2026')->assertForbidden();
        $this->get($base.'/export/monthly?year=2026')->assertForbidden();
    }
}
