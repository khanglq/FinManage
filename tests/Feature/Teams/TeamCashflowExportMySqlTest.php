<?php

namespace Tests\Feature\Teams;

use App\Models\User;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TeamCashflowExportMySqlTest extends TestCase
{
    public function test_cashflow_export_holds_team_scope_until_stream_finishes(): void
    {
        $this->assertExportBlocksConcurrentWriter('cashflow');
    }

    public function test_contribution_export_holds_team_scope_until_stream_finishes(): void
    {
        $this->assertExportBlocksConcurrentWriter('contributions');
    }

    public function test_debt_export_holds_team_scope_until_stream_finishes(): void
    {
        $this->assertExportBlocksConcurrentWriter('debt');
    }

    private function assertExportBlocksConcurrentWriter(string $kind): void
    {
        if (DB::getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved MySQL test database.');
        }
        $config = config('database.connections.mysql');
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->assertExitCode(0);
        $this->seed(PermissionSeeder::class);
        $actor = User::factory()->create(['status' => 'active']);
        $service = app(TeamScopeService::class);
        $team = $service->createTeam($actor, ['name' => 'Cashflow export race']);
        $service->roleForKey($team, 'team-owner')->givePermissionTo('reports.export');
        config(['database.connections.mysql_team_cashflow_second' => $config]);
        $second = DB::connection('mysql_team_cashflow_second');
        $second->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $response = $this->actingAs($actor)->get('/teams/'.$team->code.'/reports/'.$kind.'/export')->assertOk();
        $attempted = false;
        $blocked = false;
        DB::listen(function (QueryExecuted $query) use (&$attempted, &$blocked, $second, $team): void {
            if ($attempted || ! str_contains(strtolower($query->sql), 'for update')
                || ! str_contains(strtolower($query->sql), '`finance_scopes`')
                || ! in_array((int) $team->id, array_map('intval', $query->bindings), true)) return;
            $attempted = true;
            try {
                $second->table('finance_scopes')->where('id', $team->id)->update(['name' => 'Concurrent cashflow change']);
            } catch (\Illuminate\Database\QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1205) throw $exception;
                $blocked = true;
            }
        });
        $this->assertStringContainsString($kind === 'cashflow' ? 'Hạng mục' : 'Tiền tệ', $response->streamedContent());
        $this->assertTrue($attempted);
        $this->assertTrue($blocked);
        $this->assertNotSame('Concurrent cashflow change', $team->fresh()->name);
    }
}
