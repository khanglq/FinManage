<?php

namespace Tests\Feature\Projects;

use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ProjectFixture;
use Tests\TestCase;

class ProjectFinanceAccessMySqlTest extends TestCase
{
    public function test_report_export_holds_project_scope_until_stream_finishes_on_mysql(): void
    {
        if (DB::getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $this->seed(PermissionSeeder::class);
        $actor = User::factory()->create(['status' => 'active']);
        $project = ProjectFixture::create(['created_by_user_id' => $actor->id, 'name' => 'Report export race', 'code' => 'REPORT-EXPORT-RACE']);
        $scope = $project->financeScope;
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $actor->id, 'status' => 'active']);
        $role = Role::create(['project_id' => $project->id, 'finance_scope_id' => $scope->id,
            'name' => 'report-export-race-role', 'guard_name' => 'web']);
        $role->givePermissionTo(['reports.categories.view', 'reports.export']);
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($actor, $scope, $role->id);
        config(['database.connections.mysql_report_export_second' => $config]);
        $second = DB::connection('mysql_report_export_second');
        $second->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $response = $this->actingAs($actor)->get('/projects/'.$project->code.'/reports/export')->assertOk();
        $attempted = false;
        $blocked = false;
        DB::listen(function (QueryExecuted $query) use (&$attempted, &$blocked, $second, $scope): void {
            if ($attempted || ! str_contains(strtolower($query->sql), 'for update')
                || ! str_contains(strtolower($query->sql), '`finance_scopes`')
                || ! in_array((int) $scope->id, array_map('intval', $query->bindings), true)) return;
            $attempted = true;
            try {
                $second->table('finance_scopes')->where('id', $scope->id)->update(['name' => 'Concurrent report change']);
            } catch (\Illuminate\Database\QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            }
        });
        $this->assertStringContainsString('Hạng mục', $response->streamedContent());
        $this->assertTrue($attempted);
        $this->assertTrue($blocked);
        $this->assertNotSame('Concurrent report change', $scope->fresh()->name);
    }

    public function test_export_holds_project_scope_until_stream_finishes_on_mysql(): void
    {
        if (DB::getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $this->seed(PermissionSeeder::class);
        $actor = User::factory()->create(['status' => 'active']);
        $project = ProjectFixture::create(['created_by_user_id' => $actor->id, 'name' => 'Export race', 'code' => 'EXPORT-RACE']);
        $scope = $project->financeScope;
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $actor->id, 'status' => 'active']);
        $role = Role::create(['project_id' => $project->id, 'finance_scope_id' => $scope->id,
            'name' => 'export-race-role', 'guard_name' => 'web']);
        $role->givePermissionTo('transactions.export');
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($actor, $scope, $role->id);
        config(['database.connections.mysql_export_race_second' => $config]);
        $second = DB::connection('mysql_export_race_second');
        $second->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $response = $this->actingAs($actor)->get('/projects/'.$project->code.'/transactions/export')->assertOk();
        $attempted = false;
        $blocked = false;
        DB::listen(function (QueryExecuted $query) use (&$attempted, &$blocked, $second, $scope): void {
            if ($attempted || ! str_contains(strtolower($query->sql), 'for update')
                || ! str_contains(strtolower($query->sql), '`finance_scopes`')
                || ! in_array((int) $scope->id, array_map('intval', $query->bindings), true)) return;
            $attempted = true;
            try {
                $second->table('finance_scopes')->where('id', $scope->id)->update(['name' => 'Concurrent export change']);
            } catch (\Illuminate\Database\QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            }
        });
        $this->assertStringContainsString('project_code', $response->streamedContent());
        $this->assertTrue($attempted);
        $this->assertTrue($blocked);
        $this->assertNotSame('Concurrent export change', $scope->fresh()->name);
    }

    public function test_project_account_reader_holds_scope_until_response_is_built(): void
    {
        if (DB::getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $this->seed(PermissionSeeder::class);
        $actor = User::factory()->create(['status' => 'active']);
        $project = ProjectFixture::create(['created_by_user_id' => $actor->id, 'name' => 'Reader race', 'code' => 'READER-RACE']);
        $scope = $project->financeScope;
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $actor->id, 'status' => 'active']);
        $role = Role::create(['project_id' => $project->id, 'finance_scope_id' => $scope->id,
            'name' => 'reader-race-role', 'guard_name' => 'web']);
        $role->givePermissionTo('accounts.view');
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($actor, $scope, $role->id);
        config(['database.connections.mysql_project_reader_second' => $config]);
        $second = DB::connection('mysql_project_reader_second');
        $second->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $attempted = false;
        $blocked = false;
        DB::listen(function (QueryExecuted $query) use (&$attempted, &$blocked, $second, $scope): void {
            if ($attempted || ! str_contains(strtolower($query->sql), 'for update')
                || ! str_contains(strtolower($query->sql), '`finance_scopes`')
                || ! in_array((int) $scope->id, array_map('intval', $query->bindings), true)) return;
            $inReader = collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS))->contains(
                fn ($frame): bool => ($frame['class'] ?? null) === \App\Http\Middleware\ReadProjectFinanceSnapshot::class
            );
            if (! $inReader) return;
            $attempted = true;
            try {
                $second->table('finance_scopes')->where('id', $scope->id)->update(['name' => 'Concurrent change']);
            } catch (\Illuminate\Database\QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            }
        });

        $this->actingAs($actor)->get('/projects/'.$project->code.'/accounts')->assertOk();
        $this->assertTrue($attempted);
        $this->assertTrue($blocked);
        $this->assertNotSame('Concurrent change', $scope->fresh()->name);
    }

    public function test_revoked_permission_cannot_disclose_a_parent_conversion_on_two_connections(): void
    {
        if (DB::getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $this->seed(PermissionSeeder::class);
        $actor = User::factory()->create(['status' => 'active']);
        $project = ProjectFixture::create(['created_by_user_id' => $actor->id, 'name' => 'Access race', 'code' => 'ACCESS-RACE']);
        $scope = $project->financeScope;
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $actor->id, 'status' => 'active']);
        $role = Role::create(['project_id' => $project->id, 'finance_scope_id' => $scope->id,
            'name' => 'access-race-role', 'guard_name' => 'web']);
        $role->givePermissionTo('accounts.create');
        app(\App\Contracts\Auth\PermissionProvider::class)->assignRole($actor, $scope, $role->id);
        $permissionId = (int) DB::table('permissions')->where('name', 'accounts.create')->value('id');
        $parentId = (int) $scope->parent_scope_id;
        $run = DB::table('migration_runs')->insertGetId(['run_key' => (string) Str::uuid(), 'run_type' => 'timezone_change',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $parentId, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $parentId)->update(['active_change_id' => $run]);

        config(['database.connections.mysql_project_access_second' => $config]);
        $revoked = false;
        DB::listen(function (QueryExecuted $query) use (&$revoked, $role, $permissionId): void {
            if ($revoked || ! str_contains(strtolower($query->sql), 'parent_scope_id')) return;
            $inMiddleware = collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS))->contains(
                fn ($frame): bool => ($frame['class'] ?? null) === \App\Http\Middleware\EnsureProjectFinanceWritable::class
            );
            if (! $inMiddleware) return;
            $revoked = true;
            DB::connection('mysql_project_access_second')->table('role_has_permissions')
                ->where('role_id', $role->id)->where('permission_id', $permissionId)->delete();
        });

        $this->actingAs($actor)->postJson('/projects/'.$project->code.'/accounts', [
            'name' => 'Must not be created', 'opening_balance' => '0', 'type' => 'cash', 'currency' => 'VND', 'is_active' => true,
        ])->assertForbidden();
        $this->assertTrue($revoked);
        $this->assertDatabaseMissing('accounts', ['name' => 'Must not be created']);
    }
}
