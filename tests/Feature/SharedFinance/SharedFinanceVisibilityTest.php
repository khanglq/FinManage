<?php

namespace Tests\Feature\SharedFinance;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Goal;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\RolePermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SharedFinanceVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_sees_shared_finance_records_created_by_another_user(): void
    {
        [$creator, $viewer, $account, $subCategory] = $this->fixture([
            'accounts.view',
            'transactions.view',
            'budgets.view',
            'goals.view',
        ]);
        Transaction::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $creator->id,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Shared transaction',
            'amount' => '100.000',
            'transaction_date' => now()->toDateString(),
        ]);
        Budget::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $creator->id,
            'sub_category_id' => $subCategory->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'amount' => '1000.000',
            'is_active' => true,
        ]);
        Goal::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $creator->id,
            'account_id' => $account->id,
            'name' => 'Shared goal',
            'opening_amount' => '0.000',
            'target_amount' => '5000.000',
            'deposit_amount' => '0.000',
            'status' => 'active',
        ]);

        $this->actingAs($viewer)->get('/organizations/default-organization/accounts')->assertInertia(
            fn (Assert $page) => $page->has('accounts', 1)->where('accounts.0.name', 'Shared account'),
        );
        $this->actingAs($viewer)->get('/organizations/default-organization/transactions')->assertInertia(
            fn (Assert $page) => $page->where('items.data.0.name', 'Shared transaction'),
        );
        $this->actingAs($viewer)->get('/organizations/default-organization/budgets')->assertInertia(
            fn (Assert $page) => $page->has('budgets', 1),
        );
        $this->actingAs($viewer)->get('/organizations/default-organization/goals')->assertInertia(
            fn (Assert $page) => $page->has('goals', 1)->where('goals.0.name', 'Shared goal'),
        );
    }

    public function test_user_can_update_shared_records_created_by_another_user(): void
    {
        [$creator, $operator, $account, $subCategory] = $this->fixture([
            'accounts.update',
            'transactions.update',
            'budgets.update',
            'goals.update',
            'goals.deposit',
        ]);
        $transaction = Transaction::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $creator->id,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Original transaction',
            'amount' => '100.000',
            'transaction_date' => now()->toDateString(),
        ]);
        $budget = Budget::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $creator->id,
            'sub_category_id' => $subCategory->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'amount' => '1000.000',
            'is_active' => true,
        ]);
        $goal = Goal::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $creator->id,
            'account_id' => $account->id,
            'name' => 'Original goal',
            'opening_amount' => '0.000',
            'target_amount' => '5000.000',
            'deposit_amount' => '0.000',
            'status' => 'active',
        ]);

        $this->actingAs($operator)->put("/organizations/default-organization/accounts/{$account->id}", [
            'name' => 'Updated account',
            'opening_balance' => '0.000',
            'is_active' => true,
        ])->assertRedirect();
        $this->actingAs($operator)->put("/organizations/default-organization/transactions/{$transaction->id}", [
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'type' => 'expense',
            'name' => 'Updated transaction',
            'amount' => '150.000',
            'transaction_date' => now()->toDateString(),
        ])->assertRedirect();
        $this->actingAs($operator)->put("/organizations/default-organization/budgets/{$budget->id}", [
            'sub_category_id' => $subCategory->id,
            'period_start' => now()->startOfMonth()->toDateString(),
            'amount' => '1200.000',
            'is_active' => true,
        ])->assertRedirect();
        $this->actingAs($operator)->put("/organizations/default-organization/goals/{$goal->id}", [
            'account_id' => $account->id,
            'name' => 'Updated goal',
            'opening_amount' => '0.000',
            'target_amount' => '5000.000',
            'deposit_amount' => '0.000',
            'status' => 'active',
        ])->assertRedirect();
        $this->actingAs($operator)->post("/organizations/default-organization/goals/{$goal->id}/deposit", [
            'amount' => '250.000',
            'recorded_on' => '2026-11-30',
            'idempotency_key' => 'shared-goal-progress',
        ])->assertRedirect();

        $this->assertSame('Updated account', $account->fresh()->name);
        $this->assertSame('Updated transaction', $transaction->fresh()->name);
        $this->assertSame('1200.000', $budget->fresh()->amount);
        $this->assertSame('Updated goal', $goal->fresh()->name);
        $this->assertSame('250.000', $goal->fresh()->deposit_amount);
    }

    /**
     * @param  array<int, string>  $permissions
     * @return array{User, User, Account, SubCategory}
     */
    private function fixture(array $permissions): array
    {
        $this->seed(PermissionSeeder::class);
        $creator = User::factory()->create();
        $operator = User::factory()->create();
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $operator->id, 'status' => 'active']);
        $role = Role::create([
            'finance_scope_id' => $organization->id,
            'name' => 'shared-finance-operator',
            'guard_name' => 'web',
            'display_name' => 'Shared finance operator',
        ]);
        $role->givePermissionTo($permissions);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($operator, $organization, $role->id);
        $account = Account::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $creator->id,
            'name' => 'Shared account',
            'opening_balance' => '0.000',
            'is_active' => true,
        ]);
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Office', 'type' => 'expense']);
        $subCategory = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'category_id' => $category->id,
            'name' => 'Supplies',
            'depth' => 1,
            'path' => '/1/',
        ]);
        $subCategory->update(['path' => "/{$subCategory->id}/"]);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $subCategory->id],
        ]);

        return [$creator, $operator, $account, $subCategory];
    }
}
