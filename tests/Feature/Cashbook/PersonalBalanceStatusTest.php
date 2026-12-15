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
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PersonalBalanceStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_personal_and_team_account_balances_preserve_large_integer_precision(): void
    {
        $this->seed(PermissionSeeder::class);
        $user = User::factory()->create();
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $team = app(TeamScopeService::class)->createTeam($user, ['name' => 'Balance team']);
        foreach ([$personal, $team] as $scope) {
            $account = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
                'name' => 'Large wallet', 'opening_balance' => '10000000000000000', 'currency' => 'VND']);
            $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
            $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Item']);
            if ($scope->id === $team->id) {
                \App\Models\RoleCategoryPermission::create(['role_id' => app(TeamScopeService::class)->roleForKey($team, 'team-owner')->id, 'sub_category_id' => $leaf->id]);
            }
            foreach ([['settled', '401'], ['pending', '1000']] as [$status, $amount]) {
                Transaction::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
                    'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'global_sub_category_id' => $leaf->id,
                    'type' => 'expense', 'status' => $status, 'name' => $status, 'amount' => $amount, 'transaction_date' => '2026-11-30']);
            }
        }
        $this->actingAs($user)->get('/personal/finance/accounts')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('accounts.0.current_balance', '9999999999999599.000'));
        $this->get('/teams/'.$team->code.'/accounts')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('accounts.0.current_balance', '9999999999999599.000'));
    }

    public function test_dashboard_calendar_only_returns_the_current_personal_scopes_live_entries(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $scopes = app(PersonalFinanceScopeService::class);
        $scope = $scopes->getOrCreateForUser($user);
        $otherScope = $scopes->getOrCreateForUser($other);
        foreach ([[$user, $scope, 'Own calendar event'], [$other, $otherScope, 'Private event of someone else']] as [$owner, $itemScope, $name]) {
            $account = Account::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $itemScope->id,
                'name' => $name, 'opening_balance' => '0', 'currency' => 'VND']);
            $category = Category::create(['finance_scope_id' => $itemScope->id, 'name' => $name, 'type' => 'expense']);
            $leaf = SubCategory::create(['finance_scope_id' => $itemScope->id, 'category_id' => $category->id, 'name' => $name]);
            $entry = Transaction::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $itemScope->id,
                'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'global_sub_category_id' => $leaf->id,
                'type' => 'upcoming_expense', 'status' => 'upcoming', 'name' => $name,
                'amount' => '100', 'transaction_date' => '2026-11-30']);
            if ($owner->is($user)) {
                $voided = $entry->replicate();
                $voided->name = 'Voided event';
                $voided->save();
                $voided->delete();
            }
        }
        $this->actingAs($user)->get('/personal/finance')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('calendar_events', 1)
                ->where('calendar_events.0.title', 'Own calendar event')
                ->where('calendar_events.0.start', '2026-11-30'));
    }

    public function test_personal_balance_and_cashbook_totals_exclude_unsettled_entries(): void
    {
        $user = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
        $account = Account::create([
            'created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id,
            'name' => 'Wallet', 'opening_balance' => '100', 'currency' => 'VND', 'is_active' => true,
        ]);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Items', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Item', 'depth' => 1, 'path' => '/test/']);
        foreach ([['income', 'settled', '25'], ['expense', 'settled', '10'], ['expense', 'pending_confirmation', '70'], ['income', 'pending', '50']] as [$type, $status, $amount]) {
            Transaction::create([
                'created_by_user_id' => $user->id, 'finance_scope_id' => $scope->id, 'account_id' => $account->id,
                'sub_category_id' => $leaf->id, 'global_sub_category_id' => $leaf->id,
                'type' => $type, 'status' => $status, 'name' => $status, 'amount' => $amount,
                'transaction_date' => '2026-11-29',
            ]);
        }

        $this->actingAs($user)->get('/personal/finance/accounts')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('accounts.0.current_balance', '115.000'));
        $this->get('/personal/finance/transactions')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('summary.income_total', '25.000')
                ->where('summary.expense_total', '10.000')->where('summary.balance', '15.000'));
        $this->get('/personal/finance')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('summary.income_total', '25.000')
                ->where('summary.expense_total', '10.000')->where('summary.balance', '115.000')
                ->has('calendar_events', 4));
    }
}
