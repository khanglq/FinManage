<?php

namespace Tests\Feature\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Finance\FinanceContext;
use App\Models\Category;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Scopes\DefaultOrganizationScopeService;
use App\Services\Scopes\OrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationCategoryScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorizing_a_transaction_requires_explicit_scope(): void
    {
        $user = User::factory()->create();
        $before = \App\Models\FinanceScope::query()->count();
        try {
            app(CategoryScopeService::class)->authorizeTransaction($user, new Transaction());
            $this->fail('Transaction authorization must require an explicit finance context.');
        } catch (\InvalidArgumentException) {
            $this->assertSame($before, \App\Models\FinanceScope::query()->count());
        }
    }

    public function test_personal_category_filter_respects_canonical_category(): void
    {
        $user = User::factory()->create();
        $scope = app(\App\Services\Scopes\PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'personal-reader', 'guard_name' => 'web']);
        app(PermissionProvider::class)->assignRole($user, $scope, $role->id);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
        $allowed = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Allowed']);
        $denied = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Denied']);
        RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $allowed->id]);
        $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id, 'name' => 'Wallet', 'currency' => 'VND']);
        $transaction = Transaction::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $user->id,
            'account_id' => $account->id, 'sub_category_id' => $denied->id, 'global_sub_category_id' => $allowed->id,
            'name' => 'Stale dimension', 'amount' => '10', 'type' => 'expense', 'status' => 'settled', 'transaction_date' => '2026-12-05']);
        $transaction->refresh();
        $service = app(CategoryScopeService::class);
        $context = FinanceContext::personal($scope);
        $this->assertFalse($service->applyToTransactions(Transaction::query(), $user, $context)->whereKey($transaction->id)->exists());
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $service->authorizeTransaction($user, $transaction, $context);
    }

    public function test_category_grant_cannot_grant_access_to_another_leaf(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create();
        $organization = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create(['finance_scope_id' => $organization->id, 'name' => 'leaf-reader', 'guard_name' => 'web']);
        app(PermissionProvider::class)->assignRole($user, $organization, $role->id);
        $category = Category::create(['finance_scope_id' => $organization->id, 'name' => 'Expense', 'type' => 'expense']);
        $allowed = SubCategory::create(['finance_scope_id' => $organization->id, 'category_id' => $category->id, 'name' => 'Allowed']);
        $denied = SubCategory::create(['finance_scope_id' => $organization->id, 'category_id' => $category->id, 'name' => 'Denied']);
        RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $allowed->id]);
        $account = Account::create(['finance_scope_id' => $organization->id, 'created_by_user_id' => $user->id, 'name' => 'Wallet', 'currency' => 'VND']);
        $transaction = Transaction::create(['finance_scope_id' => $organization->id, 'created_by_user_id' => $user->id,
            'account_id' => $account->id, 'sub_category_id' => $denied->id, 'global_sub_category_id' => $allowed->id,
            'name' => 'Outdated dimension', 'amount' => '10', 'type' => 'expense', 'status' => 'settled', 'transaction_date' => '2026-12-05']);
        $transaction->refresh();
        $service = app(CategoryScopeService::class);
        $context = FinanceContext::organization($organization);

        $this->assertFalse($service->applyToTransactions(Transaction::query(), $user, $context)->whereKey($transaction->id)->exists());
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $service->authorizeTransaction($user, $transaction, $context);
    }

    public function test_named_organization_does_not_inherit_system_category_grants(): void
    {
        $user = $this->authorizeAsAdmin(User::factory()->create(['status' => 'active']));
        $organization = app(OrganizationScopeService::class)->create($user, [
            'name' => 'Legacy organization',
            'code' => 'legacy-org',
        ]);
        $category = Category::create([
            'finance_scope_id' => $organization->id,
            'name' => 'Legacy expenses',
            'type' => 'expense',
            'is_active' => true,
        ]);
        $leaf = SubCategory::create([
            'finance_scope_id' => $organization->id,
            'category_id' => $category->id,
            'name' => 'Legacy supplies',
            'depth' => 1,
            'path' => '/pending/',
            'is_active' => true,
        ]);
        $leaf->update(['path' => "/{$leaf->id}/"]);
        $systemRole = Role::query()->where('name', 'admin')->firstOrFail();
        RoleCategoryPermission::create(['role_id' => $systemRole->id, 'category_id' => $category->id]);
        $this->assertFalse(app(CategoryScopeService::class)->allowsSubCategory(
            $user,
            $leaf->id,
            FinanceContext::organization($organization),
        ));
    }

    public function test_default_organization_target_uses_scoped_category_grants(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $organization = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create([
            'finance_scope_id' => $organization->id,
            'name' => 'default-org-recorder',
            'guard_name' => 'web',
            'slug' => 'default-org-recorder',
            'is_system' => false,
        ]);
        app(PermissionProvider::class)->assignRole($user, $organization, $role->id);
        $category = Category::create([
            'finance_scope_id' => $organization->id,
            'name' => 'Default expenses',
            'type' => 'expense',
            'is_active' => true,
        ]);
        $leaf = SubCategory::create([
            'finance_scope_id' => $organization->id,
            'category_id' => $category->id,
            'name' => 'Supplies',
            'depth' => 1,
            'path' => '/pending/',
            'is_active' => true,
        ]);
        $leaf->update(['path' => "/{$leaf->id}/"]);
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);

        $this->assertTrue(app(CategoryScopeService::class)->allowsSubCategory(
            $user,
            $leaf->id,
            FinanceContext::organization($organization),
        ));
    }

    public function test_named_organization_category_access_uses_its_scoped_role(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $organization = app(OrganizationScopeService::class)->create($user, [
            'name' => 'Scoped organization',
            'code' => 'scoped-org',
        ]);
        $role = Role::query()->where('finance_scope_id', $organization->id)->firstOrFail();
        $category = Category::create([
            'finance_scope_id' => $organization->id,
            'name' => 'Scoped expenses',
            'type' => 'expense',
            'is_active' => true,
        ]);
        $leaf = SubCategory::create([
            'finance_scope_id' => $organization->id,
            'category_id' => $category->id,
            'name' => 'Supplies',
            'depth' => 1,
            'path' => '/pending/',
            'is_active' => true,
        ]);
        $leaf->update(['path' => "/{$leaf->id}/"]);
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);

        $this->assertTrue(app(CategoryScopeService::class)->allowsSubCategory(
            $user,
            $leaf->id,
            FinanceContext::organization($organization),
        ));
        $outsider = User::factory()->create(['status' => 'active']);
        $this->assertFalse(app(CategoryScopeService::class)->allowsSubCategory(
            $outsider,
            $leaf->id,
            FinanceContext::organization($organization),
        ));
    }
}
