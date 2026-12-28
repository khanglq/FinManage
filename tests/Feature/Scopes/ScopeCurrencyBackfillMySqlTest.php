<?php

namespace Tests\Feature\Scopes;

use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\ScopeCurrencyBackfill;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ScopeCurrencyBackfillMySqlTest extends TestCase
{
    public function test_backfill_rechecks_facts_after_an_existing_snapshot_on_mysql(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        if ($config['host'] !== '127.0.0.1' || (string) $config['port'] !== '3306'
            || ! empty($config['url']) || ! empty($config['unix_socket'])
            || DB::selectOne('select database() as name')->name !== 'finmanage_p01_test') throw new \RuntimeException('Wrong database.');
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Backfill snapshot fixture', 'currency' => 'VND']);
        DB::table('finance_scopes')->where('id', $team->id)->update(['currency_code' => null]);
        $team = $team->fresh();
        $service = app(ScopeCurrencyBackfill::class);
        $preview = $service->inspect($team);
        $key = 'backfill-current-'.Str::uuid();
        config(['database.connections.backfill_snapshot_writer' => $config]);
        $other = DB::connection('backfill_snapshot_writer');
        DB::beginTransaction();
        try {
            $this->assertSame($preview, $service->inspect($team)); // Establish an older MySQL snapshot.
            $other->table('finance_scopes')->where('id', $team->id)->update([
                'metadata' => json_encode(['currency' => 'USD'], JSON_THROW_ON_ERROR),
                'data_revision' => DB::raw('data_revision + 1'),
            ]);
            try {
                $service->apply($team, $owner, $key, $preview);
                $this->fail('Backfill must reject an old snapshot after a committed scope write.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertArrayHasKey('preview', $e->errors());
            }
            $this->assertDatabaseMissing('migration_runs', ['run_key' => $key]);
            $this->assertNull(DB::table('finance_scopes')->where('id', $team->id)->lockForUpdate()->value('currency_code'));
        } finally {
            DB::rollBack();
        }
    }

    public function test_personal_backfill_sees_team_debt_committed_after_snapshot(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        if ($config['host'] !== '127.0.0.1' || (string) $config['port'] !== '3306'
            || ! empty($config['url']) || ! empty($config['unix_socket'])
            || DB::selectOne('select database() as name')->name !== 'finmanage_p01_test') throw new \RuntimeException('Wrong database.');
        $this->seed(PermissionSeeder::class);
        $member = User::factory()->create(['status' => 'active']);
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $personal->forceFill(['currency_code' => null])->save();
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Backfill debt snapshot', 'currency' => 'VND']);
        app(TeamScopeService::class)->addAcceptedMember($team, $member);
        $batch = \App\Models\TeamSettlementBatch::create(['finance_scope_id' => $team->id,
            'period_start' => '2026-07-01', 'period_end' => '2026-07-31', 'currency' => 'VND',
            'status' => 'closed', 'closed_by_user_id' => $owner->id, 'closed_at' => now()]);
        $service = app(ScopeCurrencyBackfill::class);
        $preview = $service->inspect($personal);
        $key = 'backfill-debt-current-'.Str::uuid();
        config(['database.connections.backfill_debt_writer' => $config]);
        $other = DB::connection('backfill_debt_writer');
        DB::beginTransaction();
        try {
            $this->assertSame($preview, $service->inspect($personal));
            $other->transaction(function () use ($other, $team, $member, $batch): void {
                $other->table('finance_scopes')->where('id', $team->id)->lockForUpdate()->first();
                $other->table('team_member_settlements')->insert([
                    'batch_id' => $batch->id, 'finance_scope_id' => $team->id, 'member_user_id' => $member->id,
                    'amount_due' => '100', 'amount_paid' => '0', 'status' => 'open',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $other->table('finance_scopes')->where('id', $team->id)->increment('data_revision');
            });
            try {
                $service->apply($personal, $member, $key, $preview);
                $this->fail('A newly committed Team debt must invalidate a Personal backfill preview.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertArrayHasKey('preview', $e->errors());
            }
            $this->assertDatabaseMissing('migration_runs', ['run_key' => $key]);
            $this->assertNull(DB::table('finance_scopes')->where('id', $personal->id)->lockForUpdate()->value('currency_code'));
        } finally {
            DB::rollBack();
        }
    }

    public function test_backfill_waits_for_related_team_and_does_not_publish_partially(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        if ($config['host'] !== '127.0.0.1' || (string) $config['port'] !== '3306'
            || ! empty($config['url']) || ! empty($config['unix_socket'])
            || DB::selectOne('select database() as name')->name !== 'finmanage_p01_test') {
            throw new \RuntimeException('Wrong database.');
        }
        $this->seed(PermissionSeeder::class);
        $member = User::factory()->create(['status' => 'active']);
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $personal->forceFill(['currency_code' => null])->save();
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Backfill concurrency fixture']);
        app(TeamScopeService::class)->addAcceptedMember($team, $member);
        $teamRevision = (int) $team->fresh()->data_revision;
        $service = app(ScopeCurrencyBackfill::class);
        $preview = $service->inspect($personal);
        $this->assertSame([], $preview['exceptions']);
        $key = 'backfill-lock-'.Str::uuid();

        config(['database.connections.backfill_writer' => $config]);
        $writer = DB::connection('backfill_writer');
        $writer->beginTransaction();
        $writer->table('finance_scopes')->where('id', $team->id)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $service->apply($personal, $member, $key, $preview);
            $this->fail('A related Team writer must block publication.');
        } catch (QueryException $e) {
            $this->assertSame(1205, $e->errorInfo[1]);
        } finally {
            $writer->commit();
        }
        $this->assertDatabaseMissing('migration_runs', ['run_key' => $key]);
        $this->assertNull($personal->fresh()->currency_code);
        $this->assertSame('applied', $service->apply($personal, $member, $key, $preview)['status']);
        $this->assertSame($preview['currency'], $personal->fresh()->currency_code);
        $this->assertSame($teamRevision, (int) $team->fresh()->data_revision);
    }
}
