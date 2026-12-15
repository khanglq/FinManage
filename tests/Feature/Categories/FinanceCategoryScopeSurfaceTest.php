<?php

namespace Tests\Feature\Categories;

use App\Models\Account;
use App\Models\Category;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Queries\DashboardSummaryQuery;
use App\Services\Auth\RolePermissionService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class FinanceCategoryScopeSurfaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_and_account_balance_exclude_out_of_scope_transactions(): void
    {
        [$user, $account, $allowed, $blocked, $date] = $this->scopedFinanceFixture([
            'accounts.view',
            'transactions.view',
        ]);
        $this->transaction($user, $account, $allowed, 'Allowed expense', '100.000', $date);
        $this->transaction($user, $account, $blocked, 'Blocked expense', '900.000', $date);

        $dashboard = app(DashboardSummaryQuery::class)->handle($user, $date, \App\Finance\FinanceContext::organization($account->finance_scope_id));

        $this->assertSame('100.000', $dashboard['summary']['expense_total']);
        $this->assertNull($dashboard['summary']['account_balance_total']);
        $this->assertArrayNotHasKey('opening_balance', $dashboard['accounts'][0]);
        $this->assertArrayNotHasKey('current_balance', $dashboard['accounts'][0]);
        $this->assertSame('-100.000', $dashboard['accounts'][0]['visible_movement']);
        $this->assertSame(['Allowed expense'], $dashboard['recent_transactions']->pluck('name')->all());
        $this->assertNull($account->balanceFor($user, \App\Finance\FinanceContext::organization($account->finance_scope_id)));
    }

    public function test_calendar_only_returns_in_scope_transactions(): void
    {
        [$user, $account, $allowed, $blocked, $date] = $this->scopedFinanceFixture(['calendar.view']);
        $this->transaction($user, $account, $allowed, 'Allowed calendar row', '100.000', $date);
        $this->transaction($user, $account, $blocked, 'Blocked calendar row', '900.000', $date);

        $this->actingAs($user)
            ->get('/organizations/default-organization/calendar')
            ->assertInertia(fn (Assert $page) => $page
                ->has('events', 1)
                ->where('events.0.title', 'Allowed calendar row'));
    }

    public function test_aggregate_report_only_uses_in_scope_transactions(): void
    {
        [$user, $account, $allowed, $blocked, $date] = $this->scopedFinanceFixture([
            'reports.income-vs-expense.view',
        ]);
        $this->transaction($user, $account, $allowed, 'Allowed report row', '100.000', $date);
        $this->transaction($user, $account, $blocked, 'Blocked report row', '900.000', $date);

        $this->actingAs($user)
            ->get('/organizations/default-organization/reports/income-vs-expense?year='.$date->year)
            ->assertInertia(fn (Assert $page) => $page
                ->where('months.'.($date->month - 1).'.expense', '100.000'));
    }

    /**
     * @param  array<int, string>  $extraPermissions
     * @return array{User, Account, SubCategory, SubCategory, CarbonImmutable}
     */
    private function scopedFinanceFixture(array $extraPermissions = []): array
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create();
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
        $account = Account::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $user->id,
            'name' => 'Wallet',
            'currency' => 'VND',
            'opening_balance' => '0.000',
            'is_active' => true,
        ]);
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Food', 'type' => 'expense']);
        $allowed = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'category_id' => $category->id,
            'name' => 'Lunch',
            'depth' => 1,
            'path' => '/1/',
        ]);
        $blocked = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'category_id' => $category->id,
            'name' => 'Dinner',
            'depth' => 1,
            'path' => '/2/',
        ]);
        $role = Role::create([
            'finance_scope_id' => $organization->id,
            'name' => 'scoped-finance-reader',
            'guard_name' => 'web',
            'display_name' => 'Scoped finance reader',
        ]);
        $role->givePermissionTo(array_values(array_unique([
            'dashboard.view',
            ...$extraPermissions,
        ])));
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $organization, $role->id);
        // DashboardSummaryQuery is a system dashboard and checks system permissions separately.
        $systemRole = Role::create(['name' => 'scoped-finance-system-reader', 'guard_name' => 'web']);
        $systemRole->givePermissionTo(array_values(array_unique(['dashboard.view', ...$extraPermissions])));
        $user->assignRole($systemRole);
        // A stray system-role grant must never replace the member's scoped grant.
        \App\Models\RoleCategoryPermission::create(['role_id' => $systemRole->id, 'sub_category_id' => $blocked->id]);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $allowed->id],
        ]);

        return [$user, $account, $allowed, $blocked, CarbonImmutable::parse('2026-07-10')];
    }

    private function transaction(
        User $user,
        Account $account,
        SubCategory $subCategory,
        string $name,
        string $amount,
        CarbonImmutable $date,
    ): Transaction {
        return Transaction::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $user->id,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => $name,
            'amount' => $amount,
            'transaction_date' => $date->toDateString(),
        ]);
    }
}
