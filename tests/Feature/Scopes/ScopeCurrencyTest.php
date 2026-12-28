<?php

namespace Tests\Feature\Scopes;

use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\User;
use App\Services\Finance\CurrencyCatalog;
use App\Services\Scopes\OrganizationScopeService;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Teams\TeamCurrencyGuard;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScopeCurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_four_scopes_store_their_currency_and_do_not_follow_later_default_changes(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $this->assertSame('VND', $personal->currency_code);
        $this->assertDatabaseHas('finance_scopes', ['code' => 'default-organization', 'currency_code' => 'VND']);
        $catalog = app(CurrencyCatalog::class);
        $catalog->save(1, ['currency' => 'USD'], null);
        $this->actingAs($owner)->post('/organizations', [
            'name' => 'Org', 'code' => 'TEST-CUR-ORG', 'description' => 'Organization profile', 'currency' => 'VND',
        ])->assertSessionHasNoErrors();
        $org = FinanceScope::where('code', 'TEST-CUR-ORG')->sole();
        $this->assertSame('VND', $org->currency_code);
        $this->post('/teams', ['name' => 'Team', 'code' => 'cur-team'])->assertSessionHasNoErrors();
        $team = FinanceScope::where('code', 'cur-team')->sole();
        $this->assertSame('USD', $team->currency_code);
        $this->post('/projects', [
            'organization_id' => $org->id, 'name' => 'Project', 'code' => 'TEST-CUR-PROJECT', 'status' => 'active',
            'currency' => 'USD',
        ])->assertSessionHasNoErrors();
        $this->assertSame('USD', Project::where('code', 'TEST-CUR-PROJECT')->sole()->financeScope->currency_code);
        $next = app(PersonalFinanceScopeService::class)->getOrCreateForUser(User::factory()->create());
        $this->assertSame('USD', $next->currency_code);
        $this->assertSame('VND', $personal->fresh()->currency_code);

        $catalog->save(2, ['currency' => 'VND'], ['VND' => true, 'USD' => false]);
        $this->assertSame('USD', app(TeamCurrencyGuard::class)->inspect($team->fresh()));
        $this->assertSame('USD', $next->fresh()->currency_code);
        $this->get("/teams/{$team->code}/reports")->assertInertia(fn ($page) => $page
            ->where('summary_by_currency.USD.transaction_count', 0)->missing('summary_by_currency.VND'));
        $this->assertSame('VND', app(TeamScopeService::class)->createTeam($owner, ['name' => 'New'])->currency_code);
    }

    public function test_accounts_inherit_usd_on_all_routes_and_reject_an_independent_currency(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $catalog = app(CurrencyCatalog::class);
        $catalog->save(1, ['currency' => 'USD'], null);
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $org = app(OrganizationScopeService::class)->create($owner, ['name' => 'Org', 'code' => 'ACC-ORG']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Team']);
        $this->actingAs($owner)->post('/projects', ['name' => 'Project', 'code' => 'ACC-PROJECT',
            'organization_id' => $org->id, 'status' => 'active'])->assertSessionHasNoErrors();
        $project = Project::where('code', 'ACC-PROJECT')->sole()->financeScope;
        $catalog->save(2, ['currency' => 'VND'], ['VND' => true, 'USD' => false]);
        foreach ([
            '/personal/finance/accounts' => $personal,
            '/organizations/ACC-ORG/accounts' => $org,
            '/organizations/ACC-ORG/finance-setup/accounts' => $org,
            "/teams/{$team->code}/accounts" => $team,
            '/projects/ACC-PROJECT/accounts' => $project,
        ] as $url => $scope) {
            $data = ['name' => 'Wallet '.$url, 'opening_balance' => '0.01', 'type' => 'cash', 'is_active' => true];
            $this->postJson($url, ['currency' => 'VND', 'opening_balance' => '0'] + $data)
                ->assertUnprocessable()->assertJsonValidationErrors('currency');
            $this->post($url, $data)->assertSessionHasNoErrors()->assertRedirect();
            $account = \App\Models\Account::where('finance_scope_id', $scope->id)->where('name', $data['name'])->sole();
            $this->assertSame('USD', $account->currency);
            if (! str_contains($url, 'finance-setup')) {
                $this->putJson($url.'/'.$account->id, ['currency' => 'VND'] + $data)
                    ->assertUnprocessable()->assertJsonValidationErrors('currency');
                $this->put($url.'/'.$account->id, ['name' => 'Changed'] + $data)->assertSessionHasNoErrors();
                $this->assertSame('USD', $account->fresh()->currency);
                $this->assertSame('Changed', $account->fresh()->name);
            }
        }
    }

    public function test_transaction_rejects_a_historical_account_conflicting_with_the_current_scope_currency(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $account = \App\Models\Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Wallet', 'currency' => 'VND', 'opening_balance' => '0']);
        \Illuminate\Support\Facades\DB::table('accounts')->where('id', $account->id)->update(['currency' => 'USD']);
        $category = \App\Models\Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Item']);
        try {
            \App\Models\Transaction::recordForCurrency('USD', ['finance_scope_id' => $scope->id,
                'created_by_user_id' => $owner->id, 'account_id' => $account->id, 'sub_category_id' => $leaf->id,
                'name' => 'Mismatched', 'type' => 'expense', 'status' => 'settled', 'amount' => '1.25',
                'transaction_date' => '2026-12-20']);
            $this->fail('A mismatched account must not produce a transaction.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('account_id', $e->errors());
        }
        $this->assertDatabaseMissing('transactions', ['finance_scope_id' => $scope->id, 'name' => 'Mismatched']);
    }

    public function test_personal_budget_and_unlinked_goal_inherit_usd_and_check_precision(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['currency_code' => 'USD']);
        $category = \App\Models\Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Food']);
        $this->actingAs($owner);
        $budget = ['sub_category_id' => $leaf->id, 'period_start' => '2026-11-01', 'amount' => '5.25'];
        $this->postJson('/personal/finance/budgets', ['currency_snapshot' => 'VND'] + $budget)
            ->assertUnprocessable()->assertJsonValidationErrors('currency_snapshot');
        $this->post('/personal/finance/budgets', $budget)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('budgets', ['finance_scope_id' => $scope->id, 'currency_snapshot' => 'USD']);
        $goal = ['name' => 'Independent', 'opening_amount' => '0', 'target_amount' => '10.123'];
        $this->postJson('/personal/finance/goals', $goal)->assertUnprocessable()->assertJsonValidationErrors('target_amount');
        $this->post('/personal/finance/goals', ['target_amount' => '10.25'] + $goal)->assertSessionHasNoErrors();
    }

    public function test_goal_deposit_validates_each_amount_against_scope_precision(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['currency_code' => 'USD']);
        $goal = \App\Models\Goal::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Independent', 'opening_amount' => '0', 'target_amount' => '10', 'deposit_amount' => '0']);
        // Simulate historical thousandths, so a sum can be valid even if an individual deposit is not.
        \Illuminate\Support\Facades\DB::table('goals')->where('id', $goal->id)->update(['deposit_amount' => '0.009']);
        try {
            app(\App\Actions\Goals\DepositToGoal::class)->handle($goal, $owner, '0.001', '2026-11-20', 'precision');
            $this->fail('Individual deposits must respect USD precision.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }
        $this->assertDatabaseMissing('goal_progress_history', ['goal_id' => $goal->id, 'idempotency_key' => 'precision']);
    }

    public function test_personal_scope_with_pending_team_split_requires_currency_conversion(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Debt team']);
        app(TeamScopeService::class)->addAcceptedMember($team, $member);
        $account = \App\Models\Account::create(['finance_scope_id' => $team->id, 'created_by_user_id' => $owner->id,
            'name' => 'Team account', 'opening_balance' => '0', 'currency' => 'VND']);
        $category = \App\Models\Category::create(['finance_scope_id' => $team->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id, 'name' => 'Item']);
        $transaction = \App\Models\Transaction::recordForCurrency('VND', ['finance_scope_id' => $team->id,
            'created_by_user_id' => $owner->id, 'account_id' => $account->id, 'sub_category_id' => $leaf->id,
            'name' => 'Shared', 'type' => 'expense', 'status' => 'settled', 'amount' => '10',
            'transaction_date' => '2026-12-20']);
        \App\Models\TeamTransactionSplit::create(['finance_scope_id' => $team->id, 'transaction_id' => $transaction->id,
            'member_user_id' => $member->id, 'amount' => '10', 'status' => 'pending', 'created_by_user_id' => $owner->id]);
        $this->actingAs($member)->patchJson("/scope-settings/{$personal->id}/currency",
            ['currency' => 'USD', 'scope_settings_version' => 0])->assertUnprocessable()->assertJsonValidationErrors('currency');
        $this->assertSame('VND', $personal->fresh()->currency_code);
    }

    public function test_unreconciled_personal_scope_rejects_new_money_writes(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $account = \App\Models\Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Legacy wallet', 'currency' => 'VND', 'opening_balance' => '0']);
        $category = \App\Models\Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = \App\Models\SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Food']);
        $existing = \App\Models\Transaction::recordForCurrency('VND', ['finance_scope_id' => $scope->id,
            'created_by_user_id' => $owner->id, 'account_id' => $account->id, 'sub_category_id' => $leaf->id,
            'name' => 'Historical', 'type' => 'expense', 'status' => 'settled', 'amount' => '10', 'transaction_date' => '2026-12-20']);
        $scope->update(['currency_code' => null]);
        $this->actingAs($owner);
        $this->postJson('/personal/finance/accounts', ['name' => 'New', 'opening_balance' => '0', 'currency' => 'USD'])
            ->assertUnprocessable()->assertJsonValidationErrors('currency');
        $this->postJson('/personal/finance/transactions', ['name' => 'Expense', 'amount' => '10',
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'transaction_date' => '2026-12-20'])
            ->assertUnprocessable()->assertJsonValidationErrors('account_id');
        $this->postJson('/personal/finance/budgets', ['sub_category_id' => $leaf->id, 'period_start' => '2026-11-01',
            'amount' => '10', 'currency_snapshot' => 'VND'])->assertUnprocessable()->assertJsonValidationErrors('currency_snapshot');
        $this->postJson('/personal/finance/goals', ['name' => 'New goal', 'opening_amount' => '0', 'target_amount' => '100'])
            ->assertUnprocessable()->assertJsonValidationErrors('currency');
        try {
            $existing->update(['amount' => '12']);
            $this->fail('Existing monetary data must not be changed before reconciliation.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('account_id', $e->errors());
        }
        $this->assertSame('10.000', $existing->fresh()->amount);
        $this->assertDatabaseMissing('accounts', ['finance_scope_id' => $scope->id, 'name' => 'New']);
        $this->assertDatabaseMissing('transactions', ['finance_scope_id' => $scope->id, 'name' => 'Expense']);
    }

    public function test_only_the_owner_can_change_an_empty_scope_with_a_current_form(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $url = "/scope-settings/{$scope->id}/currency";
        $data = ['currency' => 'USD', 'scope_settings_version' => 0];
        $this->actingAs(User::factory()->create())->patchJson($url, $data)->assertForbidden();
        $this->actingAs($owner)->patchJson($url, ['currency' => 'ZZZ'] + $data)->assertJsonValidationErrors('currency');
        $this->patch($url, $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('USD', $scope->fresh()->currency_code);
        $this->assertSame(1, (int) $scope->fresh()->settings_version);
        $this->assertSame(1, (int) $scope->fresh()->data_revision);
        $this->patchJson($url, ['currency' => 'VND'] + $data)->assertJsonValidationErrors('scope_settings_version');
        $this->assertSame('USD', $scope->fresh()->currency_code);
    }

    public function test_an_account_even_zero_or_archived_requires_conversion_and_cannot_be_relabelled(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Balance']);
        $account = \App\Models\Account::create(['name' => 'Empty', 'currency' => 'VND', 'opening_balance' => '0',
            'finance_scope_id' => $team->id, 'created_by_user_id' => $owner->id]);
        $this->actingAs($owner);
        foreach ([false, true] as $archived) {
            if ($archived) {
                $account->forceFill(['deleted_at' => now()])->save();
            }
            $this->patchJson("/scope-settings/{$team->id}/currency", ['currency' => 'USD', 'scope_settings_version' => 0])
                ->assertUnprocessable()->assertJsonValidationErrors('currency');
        }
        $this->assertSame('VND', $team->fresh()->currency_code);
        $this->assertSame(0, (int) $team->fresh()->settings_version);
    }

    public function test_disabled_or_unknown_currency_cannot_create_a_team_organization_or_project(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create();
        $org = app(OrganizationScopeService::class)->create($owner, ['name' => 'Parent', 'code' => 'PARENT']);
        app(CurrencyCatalog::class)->save(1, ['currency' => 'VND'], ['VND' => true, 'USD' => false]);
        $this->actingAs($owner);
        foreach (['USD', 'EUR'] as $currency) {
            foreach (['organizations', 'teams', 'projects'] as $uri) {
                $code = strtoupper($uri).'-'.$currency;
                $this->postJson('/'.$uri, ['name' => 'Invalid', 'code' => $code, 'currency' => $currency,
                    'organization_id' => $org->id, 'status' => 'active'])
                    ->assertUnprocessable()->assertJsonValidationErrors('currency');
                $this->assertDatabaseMissing('finance_scopes', ['code' => $code]);
            }
        }
    }
}
