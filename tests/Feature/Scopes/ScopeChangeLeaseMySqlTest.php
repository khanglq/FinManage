<?php

namespace Tests\Feature\Scopes;

use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\ScopeChangeLease;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ScopeChangeLeaseMySqlTest extends TestCase
{
    public function test_another_connection_cannot_replace_the_lease_during_a_batch(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved MySQL test database.');
        }
        $config = config('database.connections.mysql');
        if (($config['host'] ?? null) !== '127.0.0.1' || (string) ($config['port'] ?? '') !== '3306'
            || ! empty($config['url']) || ! empty($config['unix_socket'])
            || DB::connection('mysql')->selectOne('select database() as name')->name !== 'finmanage_p01_test') {
            throw new \RuntimeException('Refusing to reset a database outside the approved test target.');
        }
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $owner = User::factory()->create();
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $runId = DB::table('migration_runs')->insertGetId(['run_key' => (string) Str::uuid(), 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => 'timezone-1', 'scope_id' => $scope->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $scope->id)->update(['active_change_id' => $runId]);
        $lease = app(ScopeChangeLease::class);
        $epoch = $lease->claim($scope->id, $runId, 60);
        config(['database.connections.lease_second' => $config]);
        $second = DB::connection('lease_second');
        $second->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $blocked = false;
        $lease->execute($scope->id, $runId, $epoch, function () use ($second, $runId, &$blocked): void {
            try {
                $second->table('migration_runs')->where('id', $runId)->update(['lease_epoch' => DB::raw('lease_epoch + 1')]);
            } catch (QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            }
            DB::table('migration_runs')->where('id', $runId)->update(['checkpoint' => 'batch-complete']);
        });
        $this->assertTrue($blocked);
        $this->assertSame($epoch, (int) $second->table('migration_runs')->where('id', $runId)->value('lease_epoch'));
        $this->assertSame('batch-complete', $second->table('migration_runs')->where('id', $runId)->value('checkpoint'));
    }
}
