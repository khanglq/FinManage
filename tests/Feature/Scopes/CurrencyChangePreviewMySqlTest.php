<?php

namespace Tests\Feature\Scopes;

use App\Models\Setting;
use App\Models\User;
use App\Services\Scopes\CurrencyChangePreviewRegistry;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CurrencyChangePreviewMySqlTest extends TestCase
{
    public function test_preview_reads_current_facts_after_an_existing_mysql_snapshot(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        if ($config['host'] !== '127.0.0.1' || (string) $config['port'] !== '3306'
            || ! empty($config['url']) || ! empty($config['unix_socket'])
            || DB::selectOne('select database() as name')->name !== 'finmanage_p01_test') throw new \RuntimeException('Wrong database.');
        $member = User::factory()->create(['status' => 'active']);
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $personal->forceFill(['currency_code' => 'VND'])->save();
        config(['database.connections.currency_preview_snapshot_writer' => $config]);
        $other = DB::connection('currency_preview_snapshot_writer');
        DB::beginTransaction();
        try {
            $oldRevision = (int) DB::table('finance_scopes')->where('id', $personal->id)->value('data_revision');
            $other->transaction(function () use ($other, $personal, $member): void {
                $other->table('finance_scopes')->where('id', $personal->id)->lockForUpdate()->first();
                $other->table('accounts')->insert(['finance_scope_id' => $personal->id, 'created_by_user_id' => $member->id,
                    'name' => 'Current preview account', 'currency' => 'VND', 'opening_balance' => '100000',
                    'created_at' => now(), 'updated_at' => now()]);
                $other->table('finance_scopes')->where('id', $personal->id)->increment('data_revision');
            });
            $preview = app(\App\Services\Scopes\CurrencyChangePreview::class)->inspect($personal, $member, 'USD', '0.00004');
            $this->assertSame(1, $preview['counts']['accounts']);
            $this->assertSame($oldRevision + 1, $preview['data_revision']);
            $this->assertSame('4.000', $preview['sample_accounts'][0]['after']);
        } finally {
            DB::rollBack();
        }
    }

    public function test_preview_rejects_a_new_unfenced_team_dependency(): void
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
        $personal->forceFill(['currency_code' => 'VND'])->save();
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'New preview dependency', 'currency' => 'VND']);
        $batch = \App\Models\TeamSettlementBatch::create(['finance_scope_id' => $team->id,
            'period_start' => '2026-07-01', 'period_end' => '2026-07-31', 'currency' => 'VND',
            'status' => 'closed', 'closed_by_user_id' => $owner->id, 'closed_at' => now()]);
        config(['database.connections.preview_new_dependency' => $config]);
        $other = DB::connection('preview_new_dependency');
        DB::beginTransaction();
        try {
            $this->assertSame(0, DB::table('team_member_settlements')->where('member_user_id', $member->id)->count());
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
                app(\App\Services\Scopes\CurrencyChangePreview::class)->inspect($personal, $member, 'USD', '0.00004');
                $this->fail('Preview must reject a newly discovered dependency before using it.');
            } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
        } finally {
            DB::rollBack();
        }
    }

    public function test_preview_waits_for_related_team_before_inspecting(): void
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
        Setting::whereNull('user_id')->where('key', 'currency_catalog')->update(['value' => [
            ['code' => 'VND', 'scale' => 0, 'enabled' => true], ['code' => 'USD', 'scale' => 2, 'enabled' => true],
        ]]);
        $member = User::factory()->create(['status' => 'active']);
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $personal->forceFill(['currency_code' => 'VND'])->save();
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Currency preview lock']);
        app(TeamScopeService::class)->addAcceptedMember($team, $member);
        $teamRevision = (int) $team->fresh()->data_revision;
        $before = DB::table('migration_runs')->where('run_type', 'currency_preview')->count();

        config(['database.connections.preview_writer' => $config]);
        $writer = DB::connection('preview_writer');
        $writer->beginTransaction();
        $writer->table('finance_scopes')->where('id', $team->id)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            app(CurrencyChangePreviewRegistry::class)->create($personal, $member, 'USD', '0.00004');
            $this->fail('Preview must wait for the related Team writer.');
        } catch (QueryException $e) {
            $this->assertSame(1205, $e->errorInfo[1]);
        } finally {
            $writer->commit();
        }
        $this->assertSame($before, DB::table('migration_runs')->where('run_type', 'currency_preview')->count());
        $preview = app(CurrencyChangePreviewRegistry::class)->create($personal, $member, 'USD', '0.00004');
        $this->assertContains('conversion_not_ready', $preview['exceptions']);
        $this->assertSame($teamRevision, (int) $team->fresh()->data_revision);
        $this->assertSame('VND', $personal->fresh()->currency_code);
    }
}
