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
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class CurrencyChangePublisherTest extends TestCase
{
    use RefreshDatabase;

    public function test_atomic_publication_replays_and_rejects_other_intents(): void
    {
        [$owner, $scope, $account, $engine] = $this->fixture();
        $registry = app(CurrencyChangePreviewRegistry::class);
        $preview = $registry->create($scope, $owner, 'USD', '0.00004');
        $first = app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'publish-test');
        $this->assertSame('USD', $scope->fresh()->currency_code);
        $this->assertSame('4.000', $account->fresh()->opening_balance);
        $this->assertSame(1, $engine->calls);
        $this->assertSame($first, app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'publish-test'));
        $this->assertSame(1, $engine->calls);
        $this->assertDatabaseHas('migration_runs', ['run_key' => 'publish-test', 'status' => 'published']);
        $other = $registry->create($scope->fresh(), $owner, 'VND', '25000');
        try {
            app(CurrencyChangePublisher::class)->confirm($other['preview_id'], $owner, 'publish-test');
            $this->fail('A run key cannot represent another preview.');
        } catch (ValidationException) {
            $this->assertSame('USD', $scope->fresh()->currency_code);
        }
    }

    public function test_failure_and_stale_preview_do_not_write_partial_data(): void
    {
        [$owner, $scope, $account, $engine] = $this->fixture();
        $registry = app(CurrencyChangePreviewRegistry::class);
        $preview = $registry->create($scope, $owner, 'USD', '0.00004');
        $engine->fail = true;
        try {
            app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'publish-failed');
            $this->fail('The simulated failure must propagate.');
        } catch (\RuntimeException) {
            $this->assertDatabaseMissing('migration_runs', ['run_key' => 'publish-failed']);
            $this->assertSame('VND', $scope->fresh()->currency_code);
            $this->assertSame('100000.000', $account->fresh()->opening_balance);
        }
        $engine->fail = false;
        $account->update(['opening_balance' => '200000']);
        try {
            app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'publish-stale');
            $this->fail('Stale preview must be rejected.');
        } catch (ConflictHttpException) {
            $this->assertDatabaseMissing('migration_runs', ['run_key' => 'publish-stale']);
            $this->assertSame('VND', $scope->fresh()->currency_code);
        }
    }

    public function test_failure_can_retry_with_same_key_without_duplicating_and_revoked_actor_is_denied(): void
    {
        [$owner, $scope, $account, $engine] = $this->fixture();
        $preview = app(CurrencyChangePreviewRegistry::class)->create($scope, $owner, 'USD', '0.00004');
        $engine->fail = true;
        try {
            app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'retry-key');
            $this->fail('Expected failure.');
        } catch (\RuntimeException) {
            $this->assertDatabaseMissing('migration_runs', ['run_key' => 'retry-key']);
        }
        $engine->fail = false;
        $result = app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'retry-key');
        $this->assertSame('USD', $result['currency']);
        $this->assertSame(1, DB::table('migration_runs')->where('run_key', 'retry-key')->count());
        $owner->update(['status' => 'inactive']);
        try {
            app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'retry-key');
            $this->fail('A revoked actor may not replay.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertSame('USD', $scope->fresh()->currency_code);
        }
    }

    private function fixture(): array
    {
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->forceFill(['currency_code' => 'VND'])->save();
        $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Wallet', 'opening_balance' => '100000', 'currency' => 'VND']);
        $engine = new class implements CurrencyChangeEngine {
            public int $calls = 0;
            public bool $fail = false;
            public function ready(): bool { return true; }
            public function apply(FinanceScope $scope, array $preview, int $runId): void
            {
                $this->calls++;
                $row = DB::table('accounts')->where('finance_scope_id', $scope->id)->first();
                DB::table('migration_items')->insert(['migration_run_id' => $runId, 'source_table' => 'accounts',
                    'source_key' => (string) $row->id, 'target_scope_key' => (string) $scope->id, 'rule_version' => 'currency-1',
                    'status' => 'applied', 'before_data' => json_encode(['opening_balance' => '100000', 'currency' => 'VND']),
                    'after_data' => json_encode(['opening_balance' => '4', 'currency' => 'USD']), 'created_at' => now(), 'updated_at' => now()]);
                DB::table('accounts')->where('finance_scope_id', $scope->id)->update(['opening_balance' => '4', 'currency' => 'USD']);
                if ($this->fail) throw new \RuntimeException('Simulated interruption.');
            }
        };
        $this->app->instance(CurrencyChangeEngine::class, $engine);

        return [$owner, $scope, $account, $engine];
    }
}
