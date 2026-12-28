<?php

namespace Tests\Feature\Reports;

use App\Models\Account;
use App\Models\Category;
use App\Models\Project;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Queries\DashboardSummaryQuery;
use App\Services\Auth\RolePermissionService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardSummaryQueryTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_totals_separate_settled_and_upcoming(): void
    {
        $user = User::factory()->create();
        $account = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'name' => 'Wallet', 'opening_balance' => '0.000', 'currency' => 'VND']);
        $incomeCategory = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Salary', 'type' => 'income']);
        $expenseCategory = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Food', 'type' => 'expense']);
        $incomeSub = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $incomeCategory->id, 'name' => 'Monthly Salary']);
        $expenseSub = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $expenseCategory->id, 'name' => 'Lunch']);
        $this->authorizeAsAdmin($user);
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create(['finance_scope_id' => $organization->id, 'name' => 'dashboard-org-reader', 'slug' => 'dashboard-org-reader', 'guard_name' => 'web']);
        $role->givePermissionTo('transactions.view');
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $organization, $role->id);
        foreach ([$incomeCategory, $expenseCategory] as $category) {
            \App\Models\RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        }
        $date = CarbonImmutable::parse('2026-07-10');

        foreach ([
            ['type' => 'income', 'amount' => '1000.000', 'sub' => $incomeSub->id],
            ['type' => 'expense', 'amount' => '250.000', 'sub' => $expenseSub->id],
            ['type' => 'upcoming_income', 'amount' => '500.000', 'sub' => $incomeSub->id],
            ['type' => 'upcoming_expense', 'amount' => '100.000', 'sub' => $expenseSub->id],
        ] as $index => $row) {
            \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
                'created_by_user_id' => $user->id,
                'account_id' => $account->id,
                'sub_category_id' => $row['sub'],
                'type' => $row['type'],
                'status' => str_starts_with($row['type'], 'upcoming') ? 'upcoming' : 'settled',
                'name' => 'Transaction '.$index,
                'amount' => $row['amount'],
                'transaction_date' => $date->toDateString(),
            ]);
        }

        $dashboard = app(DashboardSummaryQuery::class)->handle($user, $date, \App\Finance\FinanceContext::organization(app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id()));
        $summary = $dashboard['summary'];

        $this->assertSame('1000.000', $summary['income_total']);
        $this->assertSame('250.000', $summary['expense_total']);
        $this->assertSame('750.000', $summary['balance']);
        $this->assertSame('500.000', $summary['upcoming_income_total']);
        $this->assertSame('100.000', $summary['upcoming_expense_total']);
        $this->assertCount(6, $dashboard['monthly_trend']);
        $this->assertSame('1000.000', $dashboard['income_by_category'][0]['amount']);
        $this->assertSame('250.000', $dashboard['expense_by_category'][0]['amount']);
    }

    public function test_dashboard_contains_project_overview_without_mixing_project_rows_into_global_summary(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create();
        $globalRole = Role::create(['name' => 'dashboard-global-reader', 'guard_name' => 'web']);
        $globalRole->givePermissionTo('dashboard.view');
        $user->assignRole($globalRole);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $user->id, 'name' => 'Project A', 'code' => 'PROJECT-A']);
        \Tests\Support\ProjectFixture::create(['created_by_user_id' => $user->id, 'name' => 'Project B', 'code' => 'PROJECT-B']);
        $projectRole = Role::create(['project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id, 'name' => 'project-dashboard-reader', 'guard_name' => 'web']);
        $projectRole->givePermissionTo('transactions.view');
        $user->roles()->attach($projectRole->id, [
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
        ]);
        $membership = \App\Models\FinanceScopeMember::create(['finance_scope_id' => $project->finance_scope_id, 'user_id' => $user->id, 'status' => 'active']);
        $account = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => $project->finance_scope_id,
            'created_by_user_id' => $user->id,
            'project_id' => $project->id,
            'name' => 'Project Wallet',
            'opening_balance' => '0.000',
            'currency' => 'VND',
        ]);
        $category = Category::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id, 'name' => 'Project Category', 'type' => 'income']);
        $subCategory = SubCategory::create(['finance_scope_id' => $project->finance_scope_id, 'project_id' => $project->id, 'category_id' => $category->id, 'name' => 'Project Local', 'depth' => 1, 'path' => '/pending/']);
        $subCategory->update(['path' => "/{$subCategory->id}/"]);
        app(RolePermissionService::class)->syncCategoryScope($projectRole, [
            ['type' => 'sub_category', 'id' => $subCategory->id],
        ]);

        foreach ([['income', '1000.000'], ['expense', '350.000']] as [$type, $amount]) {
            \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => $project->finance_scope_id,
                'created_by_user_id' => $user->id,
                'project_id' => $project->id,
                'account_id' => $account->id,
                'sub_category_id' => $subCategory->id,
                'project_sub_category_id' => $subCategory->id,
                'type' => $type,
                'status' => 'settled',
                'name' => 'Project '.$type,
                'amount' => $amount,
                'transaction_date' => '2026-07-10',
            ]);
        }

        $outdated = \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => $project->finance_scope_id, 'created_by_user_id' => $user->id,
            'project_id' => $project->id, 'account_id' => $account->id, 'sub_category_id' => $subCategory->id,
            'project_sub_category_id' => $subCategory->id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Outdated dimension must stay hidden', 'amount' => '10', 'transaction_date' => '2026-07-11']);
        $otherLeaf = SubCategory::create(['finance_scope_id' => $project->finance_scope_id,
            'project_id' => $project->id, 'category_id' => $subCategory->category_id, 'name' => 'No grant']);
        \Illuminate\Support\Facades\DB::table('transactions')->where('id', $outdated->id)->update([
            'sub_category_id' => $otherLeaf->id,
        ]);

        $dashboard = app(DashboardSummaryQuery::class)->handle($user, CarbonImmutable::parse('2026-07-10'), \App\Finance\FinanceContext::organization(app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id()));

        $this->assertSame('0.000', $dashboard['summary']['income_total']);
        $this->assertSame('0.000', $dashboard['summary']['expense_total']);
        $this->assertSame(1, $dashboard['project_overview']['total_projects']);
        $this->assertSame(1, $dashboard['project_overview']['active_projects']);
        $this->assertSame('1000.000', $dashboard['project_overview']['income_total']);
        $this->assertSame('350.000', $dashboard['project_overview']['expense_total']);
        $this->assertSame('650.000', $dashboard['project_overview']['net_total']);
        $this->assertCount(1, $dashboard['project_overview']['top_projects']);
        $this->assertSame('Project A', $dashboard['project_overview']['top_projects'][0]['name']);
        $this->assertSame('PROJECT-A', $dashboard['project_overview']['top_projects'][0]['code']);
        $this->assertSame('650.000', $dashboard['project_overview']['top_projects'][0]['net_total']);
        $this->assertCount(2, $dashboard['project_overview']['recent_transactions']);
        $this->assertSame('Project expense', $dashboard['project_overview']['recent_transactions'][0]['name']);
        $this->assertSame('PROJECT-A', $dashboard['project_overview']['recent_transactions'][0]['project_code']);

        $project->financeScope->update(['currency_code' => null]); // Legacy mixed-currency data.
        $usd = \Tests\Support\LegacyCurrencyFixture::account(['finance_scope_id' => $project->finance_scope_id, 'created_by_user_id' => $user->id, 'project_id' => $project->id,
            'name' => 'Dollar wallet', 'opening_balance' => '0', 'currency' => 'USD']);
        \Tests\Support\LegacyCurrencyFixture::transaction(['finance_scope_id' => $project->finance_scope_id, 'created_by_user_id' => $user->id, 'project_id' => $project->id, 'account_id' => $usd->id,
            'sub_category_id' => $subCategory->id, 'project_sub_category_id' => $subCategory->id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'USD expense', 'amount' => '5.25', 'transaction_date' => '2026-07-10']);
        $mixed = app(DashboardSummaryQuery::class)->handle($user, CarbonImmutable::parse('2026-07-10'), \App\Finance\FinanceContext::organization(app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id()))['project_overview'];
        $this->assertNull($mixed['expense_total']);
        $this->assertSame('350.000', $mixed['summary_by_currency']['VND']['expense_total']);
        $this->assertSame('5.250', $mixed['summary_by_currency']['USD']['expense_total']);
        $this->assertCount(2, $mixed['top_projects']);
        $membership->update(['status' => 'removed']);
        $revoked = app(DashboardSummaryQuery::class)->handle($user, CarbonImmutable::parse('2026-07-10'), \App\Finance\FinanceContext::organization(app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id()))['project_overview'];
        $this->assertSame(0, $revoked['total_projects']);
        $this->assertCount(0, $revoked['recent_transactions']);
    }
}
