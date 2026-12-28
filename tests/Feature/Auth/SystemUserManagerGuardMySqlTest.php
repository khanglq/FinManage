<?php

namespace Tests\Feature\Auth;

use App\Services\Auth\SystemUserManagerGuard;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SystemUserManagerGuardMySqlTest extends TestCase
{
    public function test_system_manager_mutations_are_serialized_on_mysql(): void
    {
        $config = config('database.connections.mysql');
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_DATABASE') !== 'finmanage_p01_test'
            || $config['host'] !== '127.0.0.1' || (string) $config['port'] !== '3306' || ! empty($config['url'])
            || DB::selectOne('select database() as name')->name !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $this->assertSame(2, DB::table('permissions')->whereIn('name', ['settings.roles.manage', 'settings.users.manage'])->where('guard_name', 'web')->count());
        config(['database.connections.p06_manager_lock' => $config]);
        $other = DB::connection('p06_manager_lock');
        $other->beginTransaction();
        $other->table('permissions')->whereIn('name', ['settings.roles.manage', 'settings.users.manage'])
            ->where('guard_name', 'web')->orderBy('id')->lockForUpdate()->get();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            DB::transaction(fn () => app(SystemUserManagerGuard::class)->lock());
            $this->fail('The second manager update must wait for the same lock.');
        } catch (QueryException $exception) {
            $this->assertSame(1205, (int) $exception->errorInfo[1]);
        } finally {
            $other->rollBack();
        }
        DB::transaction(fn () => app(SystemUserManagerGuard::class)->lock());
        $this->assertTrue(true);
    }
}
