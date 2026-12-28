<?php

namespace Tests\Feature\Scopes;

use App\Models\Account;
use App\Models\Setting;
use App\Models\User;
use App\Services\Scopes\CurrencyChangeEngine;
use App\Services\Scopes\CurrencyChangePreviewRegistry;
use App\Services\Scopes\CurrencyChangePublisher;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\StandaloneCurrencyChangeEngine;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class StandaloneCurrencyConversionMySqlTest extends TestCase
{
    public function test_real_engine_rejects_stale_preview_after_a_concurrent_writer(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        if ($config['host'] !== '127.0.0.1' || (string) $config['port'] !== '3306'
            || ! empty($config['url']) || ! empty($config['unix_socket'])
            || DB::selectOne('select database() as name')->name !== 'finmanage_p01_test') throw new \RuntimeException('Wrong database.');
        Setting::whereNull('user_id')->where('key', 'currency_catalog')->update(['value' => [
            ['code' => 'VND', 'scale' => 0, 'enabled' => true], ['code' => 'USD', 'scale' => 2, 'enabled' => true],
        ]]);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->forceFill(['currency_code' => 'USD'])->save();
        $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Wallet', 'opening_balance' => '10', 'currency' => 'USD']);
        $this->app->instance(CurrencyChangeEngine::class, new StandaloneCurrencyChangeEngine());
        $registry = app(CurrencyChangePreviewRegistry::class);
        $preview = $registry->create($scope, $owner, 'VND', '25000');
        $key = 'standalone-concurrent-'.Str::uuid();
        config(['database.connections.standalone_writer' => $config]);
        $writer = DB::connection('standalone_writer');
        $writer->beginTransaction();
        $writer->table('finance_scopes')->where('id', $scope->id)->lockForUpdate()->first();
        $writer->table('accounts')->where('id', $account->id)->update(['opening_balance' => '12']);
        $writer->table('finance_scopes')->where('id', $scope->id)->increment('data_revision');
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, $key);
            $this->fail('The writer must prevent publication.');
        } catch (QueryException $e) {
            $this->assertSame(1205, $e->errorInfo[1]);
        } finally {
            $writer->commit();
        }
        try {
            app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, $key);
            $this->fail('Old preview must be rejected.');
        } catch (ConflictHttpException) {
            $this->assertDatabaseMissing('migration_runs', ['run_key' => $key]);
        }
        $fresh = $registry->create($scope->fresh(), $owner, 'VND', '25000');
        app(CurrencyChangePublisher::class)->confirm($fresh['preview_id'], $owner, $key);
        $this->assertSame('300000.000', $account->fresh()->opening_balance);
        $this->assertSame('VND', $scope->fresh()->currency_code);
    }
}
