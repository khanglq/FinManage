<?php

namespace Tests\Feature\Cashbook;

use App\Models\Account;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CashbookMoneyPrecisionTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_rejects_an_account_in_a_second_currency(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($user, ['name' => 'Currency team']);
        $this->actingAs($user)->post('/teams/'.$team->code.'/accounts', [
            'name' => 'VND wallet', 'opening_balance' => '0', 'currency' => 'VND',
        ])->assertSessionHasNoErrors();
        $this->postJson('/teams/'.$team->code.'/accounts', [
            'name' => 'USD wallet', 'opening_balance' => '0', 'currency' => 'USD',
        ])->assertUnprocessable()->assertJsonValidationErrors('currency');
        $this->assertDatabaseMissing('accounts', ['finance_scope_id' => $team->id, 'name' => 'USD wallet']);
    }

    public function test_personal_cashbook_validates_amount_against_account_currency(): void
    {
        foreach (['VND', 'USD'] as $currency) {
            $user = User::factory()->create();
            $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
            $scope->update(['currency_code' => $currency]);
            $this->checkScope($user, $scope->id, '/personal/finance/transactions', $currency);
        }
    }

    public function test_team_cashbook_validates_amount_against_account_currency(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create();
        foreach (['VND', 'USD'] as $currency) {
            $team = app(TeamScopeService::class)->createTeam($user, ['name' => 'Precision team '.$currency, 'currency' => $currency]);
            $this->checkScope($user, $team->id, '/teams/'.$team->code.'/transactions', $currency);
        }
    }

    public function test_organization_cashbook_rejects_fractional_vnd(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create(['status' => 'active']);
        $organization = app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->getOrCreate();
        $role = \App\Models\Role::create(['finance_scope_id' => $organization->id, 'name' => 'org-precision', 'slug' => 'org-precision', 'guard_name' => 'web']);
        $role->givePermissionTo(['transactions.create', 'transactions.view']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($user, $organization, $role->id);
        \App\Models\FinanceScopeMember::create(['finance_scope_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
        $category = Category::create(['finance_scope_id' => $organization->id, 'name' => 'Expense', 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $organization->id, 'category_id' => $category->id, 'name' => 'Item', 'is_active' => true]);
        \App\Models\RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        $account = \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $user->id, 'finance_scope_id' => $organization->id, 'name' => 'VND', 'opening_balance' => '0', 'currency' => 'VND', 'is_active' => true]);
        $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Global amount', 'transaction_date' => '2026-11-30', 'amount' => '10.5'];
        $this->actingAs($user)->postJson('/organizations/default-organization/transactions', $payload)->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->assertDatabaseMissing('transactions', ['name' => 'Global amount']);
    }

    public function test_personal_edit_rejects_reassigning_a_transaction_to_another_currency(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $scope->update(['currency_code' => null]); // Legacy mixed ledger.
        $vnd = \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'name' => 'VND', 'opening_balance' => '0', 'currency' => 'VND', 'is_active' => true]);
        $usd = \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'name' => 'USD', 'opening_balance' => '0', 'currency' => 'USD', 'is_active' => true]);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Item', 'is_active' => true]);
        $transaction = \Tests\Support\LegacyCurrencyFixture::transaction(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'account_id' => $usd->id, 'sub_category_id' => $leaf->id, 'global_sub_category_id' => $leaf->id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Existing USD', 'amount' => '10', 'transaction_date' => '2026-11-30']);
        $payload = ['account_id' => $vnd->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
            'name' => 'Existing USD', 'amount' => '10', 'transaction_date' => '2026-11-30'];
        $this->actingAs($user)->putJson('/personal/finance/transactions/'.$transaction->id, $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->assertSame($usd->id, (int) $transaction->fresh()->account_id);
    }

    private function checkScope(User $user, int $scopeId, string $url, ?string $onlyCurrency = null): void
    {
        $category = Category::create(['finance_scope_id' => $scopeId, 'name' => 'Expense', 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $scopeId, 'category_id' => $category->id, 'name' => 'Item', 'is_active' => true]);
        if ($onlyCurrency !== null && str_starts_with($url, '/teams/')) {
            $role = \App\Models\Role::query()->where('finance_scope_id', $scopeId)->where('name', 'team-owner')->firstOrFail();
            \App\Models\RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        }
        foreach ([['VND', '10.5', '10'], ['USD', '0.001', '0.01']] as [$currency, $invalid, $valid]) {
            if ($onlyCurrency !== null && $currency !== $onlyCurrency) continue;
            $account = \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $user->id, 'finance_scope_id' => $scopeId,
                'name' => $currency, 'opening_balance' => '0', 'currency' => $currency, 'is_active' => true]);
            $payload = ['account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense',
                'name' => $currency.' transaction', 'transaction_date' => '2026-11-30'];
            $this->actingAs($user)->postJson($url, [...$payload, 'amount' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('amount');
            $this->post($url, [...$payload, 'amount' => $valid])->assertSessionHasNoErrors();
            $this->assertSame(1, Transaction::where('finance_scope_id', $scopeId)->where('account_id', $account->id)->count());
        }
    }
}
