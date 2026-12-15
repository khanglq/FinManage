<?php

namespace Tests\Feature\Personal;

use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\DefaultOrganizationScopeService;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PersonalFinanceIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_only_sees_own_personal_finance_data(): void
    {
        [$userA, $scopeA, $accountA, $subCategoryA] = $this->personalFixture('User A');
        [$userB, $scopeB, $accountB, $subCategoryB] = $this->personalFixture('User B');

        Transaction::create([
            'created_by_user_id' => $userA->id,
            'finance_scope_id' => $scopeA->id,
            'account_id' => $accountA->id,
            'sub_category_id' => $subCategoryA->id,
            'global_sub_category_id' => $subCategoryA->id,
            'type' => 'expense',
            'name' => 'User A coffee',
            'amount' => '45000.000',
            'transaction_date' => '2026-07-05',
        ]);
        Transaction::create([
            'created_by_user_id' => $userB->id,
            'finance_scope_id' => $scopeB->id,
            'account_id' => $accountB->id,
            'sub_category_id' => $subCategoryB->id,
            'global_sub_category_id' => $subCategoryB->id,
            'type' => 'expense',
            'name' => 'User B coffee',
            'amount' => '30000.000',
            'transaction_date' => '2026-07-05',
        ]);

        $this->actingAs($userA)->get('/personal/finance/accounts')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Personal/Accounts')
                ->has('accounts', 1)
                ->where('accounts.0.id', $accountA->id));

        $this->actingAs($userA)->get('/personal/finance/transactions')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Personal/Transactions/Index')
                ->where('items.data.0.name', 'User A coffee'));
    }

    public function test_same_category_name_is_allowed_across_personal_scopes(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $payload = [
            'name' => 'An uong',
            'type' => 'expense',
            'is_active' => true,
        ];

        $this->actingAs($userA)->post('/personal/finance/categories', $payload)->assertRedirect();
        $this->actingAs($userB)->post('/personal/finance/categories', $payload)->assertRedirect();

        $scopeA = app(PersonalFinanceScopeService::class)->getOrCreateForUser($userA);
        $scopeB = app(PersonalFinanceScopeService::class)->getOrCreateForUser($userB);

        $this->assertDatabaseHas('categories', [
            'finance_scope_id' => $scopeA->id,
            'name' => 'An uong',
            'type' => 'expense',
        ]);
        $this->assertDatabaseHas('categories', [
            'finance_scope_id' => $scopeB->id,
            'name' => 'An uong',
            'type' => 'expense',
        ]);
    }

    public function test_user_cannot_mutate_another_users_personal_records(): void
    {
        [$userA, , $accountA] = $this->personalFixture('User A');
        [$userB] = $this->personalFixture('User B');

        $this->actingAs($userB)->put("/personal/finance/accounts/{$accountA->id}", [
            'name' => 'Stolen wallet',
            'opening_balance' => '1.000',
            'type' => 'cash',
            'currency' => 'VND',
            'is_active' => true,
        ])->assertNotFound();

        $this->assertDatabaseHas('accounts', [
            'id' => $accountA->id,
            'created_by_user_id' => $userA->id,
            'name' => 'User A Wallet',
        ]);
    }

    public function test_organization_scope_does_not_include_personal_data(): void
    {
        [$user, , $account] = $this->personalFixture('Personal User');
        $organizationScope = app(DefaultOrganizationScopeService::class)->getOrCreate();

        Account::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => $organizationScope->id,
            'name' => 'Organization Wallet',
            'opening_balance' => '1.000',
        ]);

        $this->assertSame(1, Account::query()->global()->count());
        $this->assertFalse(Account::query()->global()->whereKey($account->id)->exists());
    }

    /**
     * @return array{0: User, 1: FinanceScope, 2: Account, 3: SubCategory}
     */
    private function personalFixture(string $name): array
    {
        $user = User::factory()->create(['name' => $name]);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = Account::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => $scope->id,
            'name' => "{$name} Wallet",
            'opening_balance' => '100000.000',
        ]);
        $category = Category::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => $scope->id,
            'name' => 'An uong',
            'type' => 'expense',
        ]);
        $subCategory = SubCategory::create([
            'created_by_user_id' => $user->id,
            'finance_scope_id' => $scope->id,
            'category_id' => $category->id,
            'name' => 'Ca phe',
        ]);

        return [$user, $scope, $account, $subCategory];
    }
}
