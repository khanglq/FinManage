<?php

namespace Tests\Feature\Reports;

use App\Models\Account;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Queries\DashboardSummaryQuery;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardProductionParityTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_defaults_to_the_organization_local_month(): void
    {
        \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-12-31 17:30:00', 'UTC'));
        try {
            $scope = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
            $scope->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
            $result = app(DashboardSummaryQuery::class)->handle(User::factory()->create(), context: \App\Finance\FinanceContext::organization($scope));
            $this->assertSame(['start' => '2027-01-01', 'end' => '2027-01-31'], $result['period']);
        } finally {
            \Carbon\CarbonImmutable::setTestNow();
        }
    }

    public function test_dashboard_summary_contains_production_parity_widgets(): void
    {
        $user = User::factory()->create();
        $account = Account::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'created_by_user_id' => $user->id, 'name' => 'Wallet', 'opening_balance' => '0.000', 'currency' => 'VND']);
        $incomeCategory = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Salary', 'type' => 'income']);
        $expenseCategory = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Food', 'type' => 'expense']);
        $incomeSub = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $incomeCategory->id, 'name' => 'Monthly Salary']);
        $expenseSub = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $expenseCategory->id, 'name' => 'Lunch']);
        $this->authorizeAsAdmin($user);
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $role = \App\Models\Role::create(['finance_scope_id' => $organization->id, 'name' => 'dashboard-org-reader', 'slug' => 'dashboard-org-reader', 'guard_name' => 'web']);
        $role->givePermissionTo('transactions.view');
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $organization, $role->id);
        foreach ([$incomeCategory, $expenseCategory] as $category) {
            \App\Models\RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        }
        $date = CarbonImmutable::parse('2026-07-10');

        foreach ([
            ['type' => 'income', 'name' => 'Today income', 'amount' => '1000.000', 'sub' => $incomeSub->id, 'date' => '2026-07-10'],
            ['type' => 'expense', 'name' => 'Today expense', 'amount' => '250.000', 'sub' => $expenseSub->id, 'date' => '2026-07-10'],
            ['type' => 'income', 'name' => 'Old income', 'amount' => '300.000', 'sub' => $incomeSub->id, 'date' => '2026-07-01'],
            ['type' => 'expense', 'name' => 'Old expense', 'amount' => '75.000', 'sub' => $expenseSub->id, 'date' => '2026-07-02'],
        ] as $row) {
            Transaction::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
                'created_by_user_id' => $user->id,
                'account_id' => $account->id,
                'sub_category_id' => $row['sub'],
                'type' => $row['type'],
                'status' => 'settled',
                'name' => $row['name'],
                'amount' => $row['amount'],
                'transaction_date' => $row['date'],
            ]);
        }

        $dashboard = app(DashboardSummaryQuery::class)->handle($user, $date, \App\Finance\FinanceContext::organization(app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id()));

        $this->assertSame('1300.000', $dashboard['summary']['income_total']);
        $this->assertSame('325.000', $dashboard['summary']['expense_total']);
        $this->assertSame('1000.000', $dashboard['summary']['income_today_total']);
        $this->assertSame('250.000', $dashboard['summary']['expense_today_total']);
        $this->assertCount(12, $dashboard['income_vs_expense_year']);
        $this->assertSame('Today income', $dashboard['latest_income'][0]['name']);
        $this->assertSame('Today expense', $dashboard['latest_expense'][0]['name']);
        $this->assertNotEmpty($dashboard['calendar_preview']);
    }
}
