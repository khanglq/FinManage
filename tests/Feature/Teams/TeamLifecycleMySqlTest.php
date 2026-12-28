<?php

namespace Tests\Feature\Teams;

use App\Models\User;
use App\Services\Teams\TeamLifecycleService;
use App\Services\Teams\TeamScopeService;
use App\Services\Teams\TeamCurrencyGuard;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TeamLifecycleMySqlTest extends TestCase
{
    public function test_archive_waits_for_scope_writer_and_rechecks_pending_obligations(): void
    {
        $config = config('database.connections.mysql');
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_DATABASE') !== 'finmanage_p01_test'
            || $config['host'] !== '127.0.0.1' || (string) $config['port'] !== '3306' || ! empty($config['url'])
            || DB::selectOne('select database() as name')->name !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'P11 lifecycle writer lock']);
        $service = app(TeamLifecycleService::class);
        $version = $service->version($team);
        config(['database.connections.p11_lifecycle_lock' => $config]);
        $other = DB::connection('p11_lifecycle_lock');
        $other->beginTransaction();
        $other->table('finance_scopes')->where('id', $team->id)->lockForUpdate()->first();
        $operation = $other->table('finance_operations')->insertGetId(['type' => 'team_contribution',
            'status' => 'pending_confirmation', 'initiated_by_user_id' => $owner->id, 'occurred_at' => now()]);
        $other->table('team_contributions')->insert(['finance_operation_id' => $operation, 'finance_scope_id' => $team->id,
            'contributor_user_id' => $owner->id, 'entry_mode' => 'personal_submitted', 'amount' => '10', 'contributed_at' => '2026-01-01']);
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $service->change($owner, $team, 'archived', $version);
            $this->fail('Archive must wait for a writer holding the Team lock.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('Lock wait timeout', $exception->getMessage());
        } finally {
            $other->commit();
            DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
        }
        try {
            $service->change($owner, $team, 'archived', $version);
            $this->fail('The committed pending contribution must block archive.');
        } catch (ValidationException $exception) {
            $this->assertContains(__('lang.team_lifecycle_block_contribution'), $exception->errors()['status']);
        }
        $this->assertSame('active', $team->fresh()->status);
        $this->assertDatabaseHas('team_contributions', ['finance_scope_id' => $team->id, 'finance_operation_id' => $operation]);
    }

    public function test_writer_waits_for_archive_and_then_rejects_archived_team(): void
    {
        $config = config('database.connections.mysql');
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_DATABASE') !== 'finmanage_p01_test'
            || $config['host'] !== '127.0.0.1' || (string) $config['port'] !== '3306' || ! empty($config['url'])
            || DB::selectOne('select database() as name')->name !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'P11 lifecycle archive lock']);
        $service = app(TeamLifecycleService::class);
        $primary = DB::connection();
        $primaryName = $primary->getName();
        config(['database.connections.p11_lifecycle_writer' => $config]);
        $writer = DB::connection('p11_lifecycle_writer');
        $writer->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $primary->beginTransaction();
        try {
            $service->change($owner, $team, 'archived', $service->version($team));
            DB::setDefaultConnection('p11_lifecycle_writer');
            try {
                $writer->transaction(fn () => app(TeamCurrencyGuard::class)->lockTeam((int) $team->id));
                $this->fail('A writer must wait while archive holds the Team lock.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('Lock wait timeout', $exception->getMessage());
            } finally {
                DB::setDefaultConnection($primaryName);
            }
            $primary->commit();
        } finally {
            DB::setDefaultConnection($primaryName);
            if ($primary->transactionLevel() > 0) $primary->rollBack();
        }
        DB::setDefaultConnection('p11_lifecycle_writer');
        try {
            $writer->transaction(fn () => app(TeamCurrencyGuard::class)->lockTeam((int) $team->id));
            $this->fail('A writer must reject an archived Team after the archive commits.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        } finally {
            $writer->statement('SET SESSION innodb_lock_wait_timeout = 50');
            DB::setDefaultConnection($primaryName);
        }
        $this->assertSame('archived', $team->fresh()->status);
    }
}
