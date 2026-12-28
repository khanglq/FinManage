<?php

namespace Tests\Feature\Organizations;

use App\Models\User;
use App\Services\Scopes\OrganizationScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrganizationFinanceSnapshotMySqlTest extends TestCase
{
    public function test_rollup_export_holds_scope_until_stream_finishes(): void
    {
        [$actor, $scope, $second] = $this->fixture();
        $response = $this->actingAs($actor)->get('/organizations/'.$scope->code.'/roll-up-report/export')->assertOk();
        $attempted = false;
        $blocked = false;
        DB::listen(function (QueryExecuted $query) use (&$attempted, &$blocked, $scope, $second): void {
            if ($attempted || ! str_contains(strtolower($query->sql), 'for update')
                || ! str_contains(strtolower($query->sql), '`finance_scopes`')
                || ! in_array((int) $scope->id, array_map('intval', $query->bindings), true)) return;
            $attempted = true;
            try { $second->table('finance_scopes')->where('id', $scope->id)->update(['name' => 'Concurrent rollup change']); }
            catch (\Illuminate\Database\QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            }
        });
        $this->assertStringContainsString('Hạng mục', $response->streamedContent());
        $this->assertTrue($attempted);
        $this->assertTrue($blocked);
    }

    public function test_monthly_report_export_holds_scope_until_stream_finishes(): void
    {
        [$actor, $scope, $second] = $this->fixture();
        $response = $this->actingAs($actor)->get('/organizations/'.$scope->code.'/reports/export/monthly')->assertOk();
        $attempted = false;
        $blocked = false;
        DB::listen(function (QueryExecuted $query) use (&$attempted, &$blocked, $scope, $second): void {
            if ($attempted || ! str_contains(strtolower($query->sql), 'for update')
                || ! str_contains(strtolower($query->sql), '`finance_scopes`')
                || ! in_array((int) $scope->id, array_map('intval', $query->bindings), true)) return;
            $attempted = true;
            try {
                $second->table('finance_scopes')->where('id', $scope->id)->update(['name' => 'Concurrent monthly report change']);
            } catch (\Illuminate\Database\QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            }
        });
        $this->assertStringContainsString('category', $response->streamedContent());
        $this->assertTrue($attempted);
        $this->assertTrue($blocked);
        $this->assertNotSame('Concurrent monthly report change', $scope->fresh()->name);
    }

    public function test_account_report_export_holds_scope_until_stream_finishes(): void
    {
        [$actor, $scope, $second] = $this->fixture();
        $response = $this->actingAs($actor)->get('/organizations/'.$scope->code.'/reports/export/accounts')->assertOk();
        $attempted = false;
        $blocked = false;
        DB::listen(function (QueryExecuted $query) use (&$attempted, &$blocked, $scope, $second): void {
            if ($attempted || ! str_contains(strtolower($query->sql), 'for update')
                || ! str_contains(strtolower($query->sql), '`finance_scopes`')
                || ! in_array((int) $scope->id, array_map('intval', $query->bindings), true)) return;
            $attempted = true;
            try {
                $second->table('finance_scopes')->where('id', $scope->id)->update(['name' => 'Concurrent account report change']);
            } catch (\Illuminate\Database\QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            }
        });
        $this->assertStringContainsString('account_number', $response->streamedContent());
        $this->assertTrue($attempted);
        $this->assertTrue($blocked);
        $this->assertNotSame('Concurrent account report change', $scope->fresh()->name);
    }

    public function test_organization_export_holds_scope_until_stream_finishes(): void
    {
        [$actor, $scope, $second] = $this->fixture();
        $response = $this->actingAs($actor)->get('/organizations/'.$scope->code.'/transactions/export')->assertOk();
        $attempted = false;
        $blocked = false;
        DB::listen(function (QueryExecuted $query) use (&$attempted, &$blocked, $scope, $second): void {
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
        $this->assertStringContainsString('transaction_date', $response->streamedContent());
        $this->assertTrue($attempted);
        $this->assertTrue($blocked);
        $this->assertNotSame('Concurrent export change', $scope->fresh()->name);
    }

    public function test_organization_reader_blocks_a_simultaneous_scope_change(): void
    {
        [$actor, $scope, $second] = $this->fixture();
        $attempted = false;
        $blocked = false;
        DB::listen(function (QueryExecuted $query) use (&$attempted, &$blocked, $scope, $second): void {
            if ($attempted || ! $this->isReaderScopeLock($query, (int) $scope->id)) return;
            $attempted = true;
            try {
                $second->table('finance_scopes')->where('id', $scope->id)->update(['name' => 'Concurrent organization change']);
            } catch (\Illuminate\Database\QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            }
        });

        $this->actingAs($actor)->get('/organizations/'.$scope->code.'/goals')->assertOk();
        $this->assertTrue($attempted);
        $this->assertTrue($blocked);
        $this->assertNotSame('Concurrent organization change', $scope->fresh()->name);
    }

    public function test_organization_reader_rechecks_permission_revoked_before_scope_lock(): void
    {
        [$actor, $scope, $second] = $this->fixture();
        $roleId = (int) DB::table('model_has_roles')->where('finance_scope_id', $scope->id)->where('model_id', $actor->id)->value('role_id');
        $permissionId = (int) DB::table('permissions')->where('name', 'goals.view')->value('id');
        $revoked = false;
        DB::listen(function (QueryExecuted $query) use (&$revoked, $scope, $second, $roleId, $permissionId): void {
            if ($revoked || ! $this->isReaderScopeLock($query, (int) $scope->id)) return;
            $revoked = true;
            $second->table('role_has_permissions')->where('role_id', $roleId)->where('permission_id', $permissionId)->delete();
        });

        $this->actingAs($actor)->getJson('/organizations/'.$scope->code.'/goals')->assertForbidden();
        $this->assertTrue($revoked);
    }

    private function fixture(): array
    {
        if (DB::getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $this->seed(PermissionSeeder::class);
        $actor = User::factory()->create(['status' => 'active']);
        $scope = app(OrganizationScopeService::class)->create($actor, ['name' => 'Snapshot org', 'code' => 'SNAPSHOT-ORG']);
        config(['database.connections.mysql_organization_reader_second' => $config]);
        $second = DB::connection('mysql_organization_reader_second');
        $second->statement('SET SESSION innodb_lock_wait_timeout = 1');

        return [$actor, $scope, $second];
    }

    private function isReaderScopeLock(QueryExecuted $query, int $scopeId): bool
    {
        return str_contains(strtolower($query->sql), 'for update')
            && str_contains(strtolower($query->sql), '`finance_scopes`')
            && in_array($scopeId, array_map('intval', $query->bindings), true)
            && collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS))->contains(
                fn ($frame): bool => ($frame['class'] ?? null) === \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class
            );
    }
}
