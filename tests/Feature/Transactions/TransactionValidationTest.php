<?php

namespace Tests\Feature\Transactions;

use App\Models\Account;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransactionValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_organization_transaction_requires_local_category_and_rejects_obsolete_field(): void
    {
        $user = $this->authorizeAsAdmin(User::factory()->create());
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
        $role = \App\Models\Role::create(['finance_scope_id' => $organization->id, 'name' => 'local-category-writer', 'guard_name' => 'web']);
        $role->givePermissionTo('transactions.create');
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $organization, $role->id);
        $account = Account::create(['finance_scope_id' => $organization->id, 'name' => 'Wallet', 'currency' => 'VND']);
        $category = Category::create(['finance_scope_id' => $organization->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $organization->id, 'category_id' => $category->id, 'name' => 'Local']);
        \App\Models\RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $leaf->id]);
        $payload = ['account_id' => $account->id, 'type' => 'expense', 'name' => 'Old field', 'amount' => '100', 'transaction_date' => '2026-12-05'];

        $this->actingAs($user)->postJson('/organizations/default-organization/transactions', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('sub_category_id');
        $this->postJson('/organizations/default-organization/transactions', [...$payload, 'global_sub_category_id' => $leaf->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['sub_category_id', 'global_sub_category_id']);
        $this->assertDatabaseMissing('transactions', ['name' => 'Old field']);
    }

    public function test_transaction_rejects_subcategory_with_opposite_direction(): void
    {
        $user = User::factory()->create();
        $account = Account::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Wallet', 'opening_balance' => '0.000']);
        $category = Category::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'name' => 'Food', 'type' => 'expense']);
        $subCategory = SubCategory::create(['finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(), 'category_id' => $category->id, 'name' => 'Lunch']);
        $this->authorizeAsAdmin($user);
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
        $role = \App\Models\Role::create(['finance_scope_id' => $organization->id, 'name' => 'transaction-writer', 'guard_name' => 'web']);
        $role->givePermissionTo('transactions.create');
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $organization, $role->id);
        \App\Models\RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $subCategory->id]);

        $this->actingAs($user)->post('/organizations/default-organization/transactions', [
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'type' => 'income',
            'name' => 'Bad income',
            'amount' => '1000.000',
            'transaction_date' => now()->toDateString(),
        ])->assertSessionHasErrors('sub_category_id');

        $this->assertDatabaseMissing('transactions', [
            'name' => 'Bad income',
            'type' => 'income',
            'sub_category_id' => $subCategory->id,
        ]);
    }
}
