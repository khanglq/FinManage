<?php

namespace Tests\Feature\Personal;

use App\Models\Account;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PersonalDashboardCalendarTest extends TestCase
{
    use RefreshDatabase;

    public function test_calendar_detail_contains_only_the_owners_transaction_and_its_historical_currency(): void
    {
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['currency_code' => 'USD']);
        $account = Account::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id,
            'name' => 'Personal USD', 'opening_balance' => '0', 'currency' => 'USD', 'is_active' => true]);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Living', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Internet']);
        $transaction = Transaction::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'upcoming_expense',
            'status' => 'upcoming', 'name' => 'Internet bill', 'amount' => '5.25', 'transaction_date' => '2026-12-07']);
        $other = User::factory()->create();
        $otherScope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($other);
        $otherAccount = Account::create(['created_by_user_id' => $other->id, 'finance_scope_id' => $otherScope->id,
            'name' => 'Other', 'opening_balance' => '0', 'currency' => 'VND', 'is_active' => true]);
        $otherCategory = Category::create(['finance_scope_id' => $otherScope->id, 'name' => 'Other', 'type' => 'expense']);
        $otherLeaf = SubCategory::create(['finance_scope_id' => $otherScope->id, 'category_id' => $otherCategory->id, 'name' => 'Other']);
        Transaction::create(['created_by_user_id' => $other->id, 'finance_scope_id' => $otherScope->id,
            'account_id' => $otherAccount->id, 'sub_category_id' => $otherLeaf->id, 'type' => 'expense',
            'status' => 'settled', 'name' => 'Private', 'amount' => '100', 'transaction_date' => '2026-12-07']);

        $this->actingAs($owner)->get('/personal/finance')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('calendar_events', 1)->where('calendar_events.0.id', $transaction->id)
            ->where('calendar_events.0.account_id', $account->id)->where('calendar_events.0.account', 'Personal USD')
            ->where('calendar_events.0.category', 'Living')->where('calendar_events.0.sub_category', 'Internet')
            ->where('calendar_events.0.currency', 'USD')->has('calendar_payment_accounts', 1)->where('calendar_only', false));

        $this->get('/personal/finance/calendar')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Personal/Dashboard')->where('calendar_only', true)
            ->has('calendar_events', 1)->where('calendar_events.0.id', $transaction->id)
            ->where('calendar_events.0.currency', 'USD')->has('calendar_payment_accounts', 1));
    }
}
