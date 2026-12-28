<?php

namespace Tests\Feature\Scopes;

use App\Models\Account;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\CurrencyChangeEngine;
use App\Services\Scopes\CurrencyChangePreviewRegistry;
use App\Services\Scopes\CurrencyChangePublisher;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\StandaloneCurrencyChangeEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StandaloneCurrencyConversionTest extends TestCase
{
    use RefreshDatabase;

    public function test_conversion_never_publishes_a_value_the_database_cannot_store_exactly(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['currency_code' => 'VND']);
        $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Large wallet', 'opening_balance' => '100000000000000', 'currency' => 'VND']);
        $this->app->instance(CurrencyChangeEngine::class, new StandaloneCurrencyChangeEngine());
        $preview = app(CurrencyChangePreviewRegistry::class)->create($scope, $owner, 'USD', '0.9999999999999999');
        $publisher = app(CurrencyChangePublisher::class);
        if (DB::getDriverName() === 'sqlite') {
            try {
                $publisher->confirm($preview['preview_id'], $owner, 'large-sqlite-conversion');
                $this->fail('A rounded database write must never be published as exact.');
            } catch (\Illuminate\Validation\ValidationException $error) {
                $this->assertArrayHasKey('amount', $error->errors());
                $this->assertSame('VND', $scope->fresh()->currency_code);
                $this->assertSame('VND', $account->fresh()->currency);
                $this->assertDatabaseMissing('migration_runs', ['run_key' => 'large-sqlite-conversion']);
            }
        } else {
            $publisher->confirm($preview['preview_id'], $owner, 'large-mysql-conversion');
            $this->assertSame('USD', $scope->fresh()->currency_code);
            $this->assertSame('99999999999999.990', $account->fresh()->opening_balance);
        }
    }

    public function test_converts_account_and_all_transaction_history_once_with_audit(): void
    {
        [$owner, $scope, $account, $transactions] = $this->fixture();
        $lockedAt = $account->fresh()->currency_locked_at;
        $this->app->instance(CurrencyChangeEngine::class, new StandaloneCurrencyChangeEngine());
        $preview = app(CurrencyChangePreviewRegistry::class)->create($scope, $owner, 'VND', '25000');
        $result = app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'standalone-convert');
        $this->assertSame('VND', $scope->fresh()->currency_code);
        $this->assertSame('250000.000', $account->fresh()->opening_balance);
        $this->assertEquals($lockedAt, $account->fresh()->currency_locked_at);
        $this->assertSame('VND', $account->fresh()->currency);
        $this->assertSame('28750.000', $transactions[0]->fresh()->amount);
        $this->assertSame('12500.000', $transactions[1]->fresh()->amount);
        $this->assertSame('2500000.000', $transactions[2]->fresh()->amount);
        $this->assertSame('6250.000', Transaction::withTrashed()->findOrFail($transactions[3]->id)->amount);
        foreach ($transactions as $tx) {
            $this->assertSame('VND', Transaction::withTrashed()->findOrFail($tx->id)->currency_snapshot);
        }
        $this->assertSame('266250.000', $account->fresh()->balanceInOwnScope());
        $this->assertSame(5, DB::table('migration_items')->where('migration_run_id', $result['run_id'])->count());
        $this->assertSame($result, app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'standalone-convert'));
        $this->assertSame('250000.000', $account->fresh()->opening_balance);
    }

    public function test_overflow_rolls_back_every_row_and_audit(): void
    {
        [$owner, $scope, $account] = $this->fixture();
        foreach (['0', '0', '999999999999999.99'] as $amount) {
            Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
                'name' => 'Additional', 'opening_balance' => $amount, 'currency' => 'USD']);
        }
        $this->app->instance(CurrencyChangeEngine::class, new StandaloneCurrencyChangeEngine());
        $preview = app(CurrencyChangePreviewRegistry::class)->create($scope, $owner, 'VND', '25000');
        try {
            app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'standalone-overflow');
            $this->fail('Overflow must abort the whole scope.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertSame('USD', $scope->fresh()->currency_code);
            $this->assertSame('10.000', $account->fresh()->opening_balance);
            $this->assertDatabaseMissing('migration_runs', ['run_key' => 'standalone-overflow']);
        }
    }

    public function test_linked_team_operation_must_not_be_converted_as_standalone(): void
    {
        [$owner, $scope, $account, $transactions] = $this->fixture();
        $operation = \App\Models\FinanceOperation::create(['type' => 'team_contribution', 'status' => 'confirmed',
            'idempotency_key' => 'standalone-linked', 'initiated_by_user_id' => $owner->id, 'occurred_at' => now()]);
        \App\Models\FinanceOperationTransaction::create(['finance_operation_id' => $operation->id,
            'transaction_id' => $transactions[0]->id, 'role' => 'personal_outflow']);
        $this->app->instance(CurrencyChangeEngine::class, new StandaloneCurrencyChangeEngine());
        $preview = app(CurrencyChangePreviewRegistry::class)->create($scope, $owner, 'VND', '25000');
        $this->assertContains('linked_financial_operations', $preview['exceptions']);
        try {
            app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'standalone-linked-test');
            $this->fail('The other ledger must not be ignored.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertSame('USD', $scope->fresh()->currency_code);
            $this->assertSame('10.000', $account->fresh()->opening_balance);
            $this->assertDatabaseMissing('migration_runs', ['run_key' => 'standalone-linked-test']);
        }
    }

    private function fixture(): array
    {
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->update(['currency_code' => 'USD']);
        $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Wallet', 'opening_balance' => '10', 'currency' => 'USD']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Category', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Leaf']);
        $transactions = [];
        foreach ([['income','settled','1.15'], ['expense','settled','0.50'], ['expense','upcoming','100'], ['expense','settled','0.25']] as [$type, $status, $amount]) {
            $transactions[] = Transaction::recordForCurrency('USD', ['finance_scope_id' => $scope->id,
                'created_by_user_id' => $owner->id, 'account_id' => $account->id, 'sub_category_id' => $leaf->id,
                'name' => 'Fact', 'type' => $type, 'status' => $status, 'amount' => $amount, 'transaction_date' => '2026-12-20']);
        }
        $transactions[3]->delete();

        return [$owner, $scope, $account, $transactions];
    }
}
