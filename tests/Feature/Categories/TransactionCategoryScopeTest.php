<?php

namespace Tests\Feature\Categories;

use App\Models\Account;
use App\Models\Category;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Queries\TransactionReportQuery;
use App\Services\Auth\RolePermissionService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TransactionCategoryScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_empty_scope_returns_empty_transaction_data(): void
    {
        [$user, $account, $category, $allowed] = $this->financeFixture();
        $role = $this->roleWithPermissions('empty-scope', ['transactions.view']);
        $this->assignOrganizationRoles($user, [$role]);
        $this->transaction($user, $account, $allowed, 'Visible only with scope', '125.000');

        $result = app(TransactionReportQuery::class)->handle($user, context: \App\Finance\FinanceContext::organization($account->finance_scope_id));

        $this->assertCount(0, $result['items']);
        $this->assertSame('0.000', $result['summary']['income_total']);
        $this->assertSame('0.000', $result['summary']['expense_total']);
    }

    public function test_category_scope_grants_all_descendant_transactions(): void
    {
        [$user, $account, $category, $parent, $child] = $this->financeFixture(true);
        $role = $this->roleWithPermissions('category-reader', ['transactions.view']);
        $this->assignOrganizationRoles($user, [$role]);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'category', 'id' => $category->id],
        ]);
        $this->transaction($user, $account, $parent, 'Parent transaction', '100.000');
        $this->transaction($user, $account, $child, 'Child transaction', '200.000');
        $blockedCategory = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Transport', 'type' => 'expense']);
        $blockedSub = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'category_id' => $blockedCategory->id,
            'name' => 'Fuel',
            'depth' => 1,
            'path' => '/3/',
        ]);
        $this->transaction($user, $account, $blockedSub, 'Blocked transaction', '400.000');

        $result = app(TransactionReportQuery::class)->handle($user, context: \App\Finance\FinanceContext::organization($account->finance_scope_id));

        $this->assertCount(2, $result['items']);
        $this->assertSame('300.000', $result['summary']['expense_total']);
        $this->assertEqualsCanonicalizing(
            ['Parent transaction', 'Child transaction'],
            $result['items']->getCollection()->pluck('name')->all(),
        );
    }

    public function test_multiple_roles_union_their_category_scopes(): void
    {
        [$user, $account, $firstCategory, $firstSub] = $this->financeFixture();
        $secondCategory = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Transport', 'type' => 'expense']);
        $secondSub = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'category_id' => $secondCategory->id,
            'name' => 'Fuel',
            'depth' => 1,
            'path' => '/2/',
        ]);
        $firstRole = $this->roleWithPermissions('food-reader', ['transactions.view']);
        $secondRole = $this->roleWithPermissions('transport-reader', ['transactions.view']);
        $this->assignOrganizationRoles($user, [$firstRole, $secondRole]);
        app(RolePermissionService::class)->syncCategoryScope($firstRole, [
            ['type' => 'sub_category', 'id' => $firstSub->id],
        ]);
        app(RolePermissionService::class)->syncCategoryScope($secondRole, [
            ['type' => 'sub_category', 'id' => $secondSub->id],
        ]);
        $this->transaction($user, $account, $firstSub, 'Lunch', '50.000');
        $this->transaction($user, $account, $secondSub, 'Fuel', '75.000');
        $thirdCategory = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Education', 'type' => 'expense']);
        $thirdSub = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'category_id' => $thirdCategory->id,
            'name' => 'Books',
            'depth' => 1,
            'path' => '/3/',
        ]);
        $this->transaction($user, $account, $thirdSub, 'Books', '500.000');

        $result = app(TransactionReportQuery::class)->handle($user, context: \App\Finance\FinanceContext::organization($account->finance_scope_id));

        $this->assertCount(2, $result['items']);
        $this->assertSame('125.000', $result['summary']['expense_total']);
    }

    public function test_user_cannot_create_transaction_for_out_of_scope_subcategory(): void
    {
        [$user, $account, $category, $allowed] = $this->financeFixture();
        $blocked = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'category_id' => $category->id,
            'name' => 'Dinner',
            'depth' => 1,
            'path' => '/2/',
        ]);
        $role = $this->roleWithPermissions('transaction-writer', ['transactions.create']);
        $this->assignOrganizationRoles($user, [$role]);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $allowed->id],
        ]);

        $this->actingAs($user)->post('/organizations/default-organization/transactions', [
            'account_id' => $account->id,
            'sub_category_id' => $blocked->id,
            'type' => 'expense',
            'name' => 'Blocked expense',
            'amount' => '100.000',
            'transaction_date' => now()->toDateString(),
        ])->assertSessionHasErrors('sub_category_id');

        $this->assertDatabaseMissing('transactions', ['name' => 'Blocked expense']);
    }

    public function test_user_cannot_update_transaction_into_out_of_scope_subcategory(): void
    {
        [$user, $account, $category, $allowed] = $this->financeFixture();
        $blocked = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'category_id' => $category->id,
            'name' => 'Dinner',
            'depth' => 1,
            'path' => '/2/',
        ]);
        $role = $this->roleWithPermissions('transaction-editor', ['transactions.update']);
        $this->assignOrganizationRoles($user, [$role]);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $allowed->id],
        ]);
        $transaction = $this->transaction($user, $account, $allowed, 'Lunch', '100.000');

        $this->actingAs($user)->put('/organizations/default-organization/transactions/'.$transaction->id, [
            'account_id' => $account->id,
            'sub_category_id' => $blocked->id,
            'type' => 'expense',
            'name' => 'Moved expense',
            'amount' => '100.000',
            'transaction_date' => now()->toDateString(),
        ])->assertSessionHasErrors('sub_category_id');

        $this->assertSame($allowed->id, $transaction->fresh()->sub_category_id);
    }

    public function test_user_cannot_mutate_out_of_scope_transaction(): void
    {
        [$user, $account, $category, $allowed] = $this->financeFixture();
        $blocked = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'category_id' => $category->id,
            'name' => 'Dinner',
            'depth' => 1,
            'path' => '/2/',
        ]);
        $role = $this->roleWithPermissions('transaction-operator', [
            'transactions.delete',
            'transactions.pay',
            'transactions.update',
        ]);
        $this->assignOrganizationRoles($user, [$role]);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $allowed->id],
        ]);
        $transaction = $this->transaction($user, $account, $blocked, 'Blocked upcoming', '100.000');
        $transaction->update(['type' => 'upcoming_expense', 'status' => 'upcoming']);

        $this->actingAs($user)->post('/organizations/default-organization/transactions/'.$transaction->id.'/pay')->assertNotFound();
        $this->actingAs($user)->delete('/organizations/default-organization/transactions/'.$transaction->id.'/receipt')->assertNotFound();
        $this->actingAs($user)->delete('/organizations/default-organization/transactions/'.$transaction->id)->assertNotFound();

        $this->assertDatabaseHas('transactions', [
            'id' => $transaction->id,
            'status' => 'upcoming',
            'deleted_at' => null,
        ]);
    }

    public function test_transaction_export_only_contains_in_scope_rows(): void
    {
        [$user, $account, $category, $allowed] = $this->financeFixture();
        $blocked = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'category_id' => $category->id,
            'name' => 'Dinner',
            'depth' => 1,
            'path' => '/2/',
        ]);
        $role = $this->roleWithPermissions('transaction-exporter', ['transactions.export']);
        $this->assignOrganizationRoles($user, [$role]);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $allowed->id],
        ]);
        $this->transaction($user, $account, $allowed, 'Allowed export row', '100.000');
        $this->transaction($user, $account, $blocked, 'Blocked export row', '900.000');

        $this->actingAs($user)->get('/organizations/default-organization/transactions/export')->assertForbidden();
        $role->givePermissionTo('transactions.view');
        $response = $this->actingAs($user)->get('/organizations/default-organization/transactions/export')->assertOk();
        $content = $response->streamedContent();

        $this->assertStringContainsString('Allowed export row', $content);
        $this->assertStringNotContainsString('Blocked export row', $content);
    }

    public function test_transaction_page_only_exposes_allowed_subcategories(): void
    {
        [$user, $account, $category, $allowed] = $this->financeFixture();
        SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'category_id' => $category->id,
            'name' => 'Dinner',
            'depth' => 1,
            'path' => '/2/',
        ]);
        $role = $this->roleWithPermissions('transaction-option-reader', ['transactions.view']);
        $this->assignOrganizationRoles($user, [$role]);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $allowed->id],
        ]);

        $this->actingAs($user)
            ->get('/organizations/default-organization/transactions')
            ->assertInertia(fn (Assert $page) => $page
                ->has('sub_categories', 1)
                ->where('sub_categories.0.id', $allowed->id)
                ->missing('categories'));
    }

    /**
     * @return array<int, mixed>
     */
    private function financeFixture(bool $withChild = false): array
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
        ]);
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Food', 'type' => 'expense', 'is_active' => true]);
        $parent = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'category_id' => $category->id,
            'name' => 'Meals',
            'is_active' => true,
            'depth' => 1,
            'path' => '/1/',
        ]);

        if (! $withChild) {
            return [$user, $account, $category, $parent];
        }

        $child = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'category_id' => $category->id,
            'parent_id' => $parent->id,
            'name' => 'Lunch',
            'is_active' => true,
            'depth' => 2,
            'path' => '/1/2/',
        ]);

        return [$user, $account, $category, $parent, $child];
    }

    private function roleWithPermissions(string $name, array $permissions): Role
    {
        $role = Role::create([
            'finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'name' => $name,
            'guard_name' => 'web',
            'display_name' => $name,
        ]);
        $role->givePermissionTo($permissions);

        return $role;
    }

    private function assignOrganizationRoles(User $user, array $roles): void
    {
        $scope = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        foreach ($roles as $role) {
            app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $scope, $role->id);
        }
    }

    private function transaction(
        User $user,
        Account $account,
        SubCategory $subCategory,
        string $name,
        string $amount,
    ): Transaction {
        return Transaction::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'created_by_user_id' => $user->id,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => $name,
            'amount' => $amount,
            'transaction_date' => now()->toDateString(),
        ]);
    }
}
