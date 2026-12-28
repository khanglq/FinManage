<?php

namespace Tests\Feature\Scopes;

use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\Setting;
use App\Models\User;
use App\Services\Scopes\CurrencyChangeEngine;
use App\Services\Scopes\CurrencyChangePreviewRegistry;
use App\Services\Scopes\CurrencyChangePublisher;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CurrencyChangePublisherMySqlTest extends TestCase
{
    public function test_preview_and_publish_use_current_rows_inside_an_older_mysql_snapshot(): void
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
        $scope->forceFill(['currency_code' => 'VND'])->save();
        $this->app->bind(CurrencyChangeEngine::class, \App\Services\Scopes\StandaloneCurrencyChangeEngine::class);
        config(['database.connections.publisher_stale_source' => $config]);
        $other = DB::connection('publisher_stale_source');
        DB::beginTransaction();
        try {
            $oldRevision = (int) DB::table('finance_scopes')->where('id', $scope->id)->value('data_revision');
            $other->transaction(function () use ($other, $scope, $owner): void {
                $other->table('finance_scopes')->where('id', $scope->id)->lockForUpdate()->first();
                $other->table('accounts')->insert(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
                    'name' => 'Publisher current account', 'currency' => 'VND', 'opening_balance' => '100000',
                    'created_at' => now(), 'updated_at' => now()]);
                $other->table('finance_scopes')->where('id', $scope->id)->increment('data_revision');
            });
            $preview = app(CurrencyChangePreviewRegistry::class)->create($scope, $owner, 'USD', '0.00004');
            $this->assertSame(1, $preview['counts']['accounts']);
            $result = app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'current-publish-'.Str::uuid());
            $this->assertSame('USD', $result['currency']);
            $row = DB::table('accounts')->where('finance_scope_id', $scope->id)->lockForUpdate()->sole();
            $this->assertSame('USD', $row->currency);
            $this->assertSame('4.000', $row->opening_balance);
            $this->assertSame($oldRevision + 2, (int) DB::table('finance_scopes')->where('id', $scope->id)->lockForUpdate()->value('data_revision'));
        } finally {
            DB::rollBack();
        }
    }

    public function test_confirm_waits_for_writer_and_rolls_back_before_retry(): void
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
        $scope->forceFill(['currency_code' => 'VND'])->save();
        $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Wallet', 'opening_balance' => '100000', 'currency' => 'VND']);
        $engine = new class implements CurrencyChangeEngine {
            public int $calls = 0;
            public function ready(): bool { return true; }
            public function apply(FinanceScope $scope, array $preview, int $runId): void {
                $this->calls++;
                $row = DB::table('accounts')->where('finance_scope_id', $scope->id)->first();
                DB::table('migration_items')->insert(['migration_run_id' => $runId, 'source_table' => 'accounts',
                    'source_key' => (string) $row->id, 'target_scope_key' => (string) $scope->id, 'rule_version' => 'currency-1',
                    'status' => 'applied', 'before_data' => json_encode(['opening_balance' => '100000', 'currency' => 'VND']),
                    'after_data' => json_encode(['opening_balance' => '4', 'currency' => 'USD']), 'created_at' => now(), 'updated_at' => now()]);
                DB::table('accounts')->where('finance_scope_id', $scope->id)->update(['opening_balance' => '4', 'currency' => 'USD']);
            }
        };
        $this->app->instance(CurrencyChangeEngine::class, $engine);
        $preview = app(CurrencyChangePreviewRegistry::class)->create($scope, $owner, 'USD', '0.00004');
        $key = 'currency-lock-'.Str::uuid();
        config(['database.connections.publisher_writer' => $config]);
        $writer = DB::connection('publisher_writer');
        $writer->beginTransaction();
        $writer->table('finance_scopes')->where('id', $scope->id)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, $key);
            $this->fail('A concurrent writer must hold the scope.');
        } catch (QueryException $e) {
            $this->assertSame(1205, $e->errorInfo[1]);
            $writer->table('finance_scopes')->where('id', $scope->id)->increment('data_revision');
        } finally {
            $writer->commit();
        }
        $this->assertDatabaseMissing('migration_runs', ['run_key' => $key]);
        $this->assertSame('VND', $scope->fresh()->currency_code);
        try {
            app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, $key);
            $this->fail('The completed writer must invalidate the old preview.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException) {
            $this->assertDatabaseMissing('migration_runs', ['run_key' => $key]);
        }
        $preview = app(CurrencyChangePreviewRegistry::class)->create($scope, $owner, 'USD', '0.00004');
        $result = app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, $key);
        $this->assertSame('USD', $scope->fresh()->currency_code);
        $this->assertSame('4.000', $account->fresh()->opening_balance);
        $this->assertEquals($result, app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, $key));
        $this->assertSame(1, $engine->calls);
    }
    public function test_a_concurrent_writer_cannot_enter_during_publication(): void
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
        $scope->forceFill(['currency_code' => 'VND'])->save();
        Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
            'name' => 'Wallet', 'opening_balance' => '100000', 'currency' => 'VND']);
        config(['database.connections.publisher_second' => $config]);
        $second = DB::connection('publisher_second');
        $second->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $engine = new class($second) implements CurrencyChangeEngine {
            public bool $blocked = false;
            public function __construct(private $second) {}
            public function ready(): bool { return true; }
            public function apply(FinanceScope $scope, array $preview, int $runId): void {
                try {
                    $this->second->table('finance_scopes')->where('id', $scope->id)->increment('data_revision');
                } catch (QueryException $e) {
                    if ((int) $e->errorInfo[1] !== 1205) throw $e;
                    $this->blocked = true;
                }
                $row = DB::table('accounts')->where('finance_scope_id', $scope->id)->first();
                DB::table('migration_items')->insert(['migration_run_id' => $runId, 'source_table' => 'accounts',
                    'source_key' => (string) $row->id, 'target_scope_key' => (string) $scope->id, 'rule_version' => 'currency-1',
                    'status' => 'applied', 'before_data' => json_encode(['opening_balance' => '100000', 'currency' => 'VND']),
                    'after_data' => json_encode(['opening_balance' => '4', 'currency' => 'USD']), 'created_at' => now(), 'updated_at' => now()]);
                DB::table('accounts')->where('finance_scope_id', $scope->id)->update(['opening_balance' => '4', 'currency' => 'USD']);
            }
        };
        $this->app->instance(CurrencyChangeEngine::class, $engine);
        $preview = app(CurrencyChangePreviewRegistry::class)->create($scope, $owner, 'USD', '0.00004');
        app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'currency-confirm-'.Str::uuid());
        $this->assertTrue($engine->blocked);
        $this->assertSame('USD', $scope->fresh()->currency_code);
    }
}
