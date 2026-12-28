<?php

namespace Tests\Feature\Scopes;

use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\User;
use App\Services\Scopes\CurrencyChangeEngine;
use App\Services\Scopes\CurrencyChangePreviewRegistry;
use App\Services\Scopes\CurrencyChangePublisher;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CurrencyChangeAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_publisher_refuses_missing_before_after_audit_and_rolls_back(): void
    {
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->forceFill(['currency_code' => 'VND'])->save();
        $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Wallet', 'opening_balance' => '100000', 'currency' => 'VND']);
        $this->app->instance(CurrencyChangeEngine::class, new class implements CurrencyChangeEngine {
            public function ready(): bool { return true; }
            public function apply(FinanceScope $scope, array $preview, int $runId): void {
                DB::table('accounts')->where('finance_scope_id', $scope->id)->update(['opening_balance' => '4', 'currency' => 'USD']);
            }
        });
        $preview = app(CurrencyChangePreviewRegistry::class)->create($scope, $owner, 'USD', '0.00004');
        try {
            app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'missing-audit');
            $this->fail('A currency change without audit must not publish.');
        } catch (\LogicException) {
            $this->assertSame('VND', $scope->fresh()->currency_code);
            $this->assertSame('100000.000', $account->fresh()->opening_balance);
            $this->assertDatabaseMissing('migration_runs', ['run_key' => 'missing-audit']);
        }
    }
}
