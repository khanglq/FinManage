<?php

namespace Tests\Feature\Scopes;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TimezoneChangeSchemaMySqlTest extends TestCase
{
    public function test_additive_change_schema_and_foreign_keys_exist_on_mysql(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->assertSame('127.0.0.1', $config['host']);
        $this->assertSame('3306', (string) $config['port']);
        $this->assertEmpty($config['unix_socket']);
        $this->assertEmpty($config['url']);
        $this->assertSame('finmanage_p01_test', DB::connection('mysql')->selectOne('select database() as name')->name);
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $this->assertTrue(Schema::hasColumn('finance_scopes', 'active_change_id'));
        $this->assertTrue(Schema::hasColumn('migration_runs', 'lease_epoch'));
        foreach ([['finance_scopes', 'active_change_id', 'migration_runs'], ['migration_runs', 'scope_id', 'finance_scopes']] as [$table, $column, $target]) {
            $this->assertTrue(DB::table('information_schema.key_column_usage')->where('table_schema', 'finmanage_p01_test')
                ->where('table_name', $table)->where('column_name', $column)->where('referenced_table_name', $target)->exists());
        }
        $migration = require database_path('migrations/2026_12_23_000003_add_scope_change_coordination.php');
        $migration->up();
        $this->assertTrue(Schema::hasColumn('migration_runs', 'scope_id'));
    }
}
