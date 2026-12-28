<?php

namespace Tests\Feature\Scopes;

use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\ScopeCurrencySettings;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ScopeCurrencyConcurrencyMySqlTest extends TestCase
{
    public function test_empty_currency_change_rechecks_a_new_account_after_an_old_snapshot(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        if ($config['host'] !== '127.0.0.1' || (string) $config['port'] !== '3306'
            || ! empty($config['url']) || ! empty($config['unix_socket'])
            || DB::selectOne('select database() as name')->name !== 'finmanage_p01_test') throw new \RuntimeException('Wrong database.');
        $this->seed(PermissionSeeder::class);
        \App\Models\Setting::whereNull('user_id')->where('key', 'currency_catalog')->update(['value' => [
            ['code' => 'VND', 'scale' => 0, 'enabled' => true], ['code' => 'USD', 'scale' => 2, 'enabled' => true],
        ]]);
        $owner = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $scope->forceFill(['currency_code' => 'VND'])->save();
        $service = app(ScopeCurrencySettings::class);
        config(['database.connections.currency_snapshot_writer' => $config]);
        $other = DB::connection('currency_snapshot_writer');
        DB::beginTransaction();
        try {
            $this->assertTrue($service->isEmpty($scope)); // Establish an older MySQL snapshot.
            $other->transaction(function () use ($other, $scope, $owner): void {
                $other->table('finance_scopes')->where('id', $scope->id)->lockForUpdate()->first();
                $other->table('accounts')->insert([
                    'finance_scope_id' => $scope->id, 'created_by_user_id' => $owner->id,
                    'name' => 'Concurrent account', 'currency' => 'VND', 'opening_balance' => '0',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $other->table('finance_scopes')->where('id', $scope->id)->increment('data_revision');
            });
            try {
                $service->changeEmptyScope($scope, $owner, 0, 'USD');
                $this->fail('An account committed after the old snapshot must prevent an empty-scope change.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertArrayHasKey('currency', $e->errors());
            }
            $this->assertSame('VND', DB::table('finance_scopes')->where('id', $scope->id)->lockForUpdate()->value('currency_code'));
        } finally {
            DB::rollBack();
        }
    }

    public function test_empty_personal_currency_change_detects_new_team_debt_after_snapshot(): void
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
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $scope->forceFill(['currency_code' => 'VND'])->save();
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Concurrent new debt', 'currency' => 'VND']);
        app(TeamScopeService::class)->addAcceptedMember($team, $member);
        $batch = \App\Models\TeamSettlementBatch::create(['finance_scope_id' => $team->id,
            'period_start' => '2026-07-01', 'period_end' => '2026-07-31', 'currency' => 'VND',
            'status' => 'closed', 'closed_by_user_id' => $owner->id, 'closed_at' => now()]);
        config(['database.connections.currency_debt_writer' => $config]);
        $other = DB::connection('currency_debt_writer');
        $service = app(ScopeCurrencySettings::class);
        DB::beginTransaction();
        try {
            $this->assertTrue($service->isEmpty($scope));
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
                $service->changeEmptyScope($scope, $member, 0, 'USD');
                $this->fail('A newly committed Team debt must prevent an empty Personal currency change.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertArrayHasKey('currency', $e->errors());
            }
            $this->assertSame('VND', DB::table('finance_scopes')->where('id', $scope->id)->lockForUpdate()->value('currency_code'));
        } finally {
            DB::rollBack();
        }
    }

    public function test_scope_access_rejects_stale_snapshot_when_account_is_created(): void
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
        $teams = app(TeamScopeService::class);
        $team = $teams->createTeam($owner, ['name' => 'Current access fixture', 'currency' => 'VND']);
        $teams->roleForKey($team, 'team-owner')->revokePermissionTo('accounts.view');
        app(\App\Services\Scopes\ScopeWriteFence::class)->run([(int) $team->id],
            fn () => app(\App\Services\Scopes\ScopeCurrentAccess::class)->assertScopedPreviewAccess($team, $owner));
        config(['database.connections.currency_access_writer' => $config]);
        $other = DB::connection('currency_access_writer');
        DB::beginTransaction();
        try {
            $this->assertFalse(DB::table('accounts')->where('finance_scope_id', $team->id)->exists());
            $other->transaction(function () use ($other, $team, $owner): void {
                $other->table('finance_scopes')->where('id', $team->id)->lockForUpdate()->first();
                $other->table('accounts')->insert([
                    'finance_scope_id' => $team->id, 'created_by_user_id' => $owner->id,
                    'name' => 'Permission fixture', 'currency' => 'VND', 'opening_balance' => '0',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $other->table('finance_scopes')->where('id', $team->id)->increment('data_revision');
            });
            $this->assertFalse(DB::table('accounts')->where('finance_scope_id', $team->id)->exists());
            try {
                app(\App\Services\Scopes\ScopeWriteFence::class)->run([(int) $team->id],
                    fn () => app(\App\Services\Scopes\ScopeCurrentAccess::class)->assertScopedPreviewAccess($team, $owner));
                $this->fail('Current access must reject a stale snapshot before returning data.');
            } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
                $this->assertTrue(true);
            }
        } finally {
            DB::rollBack();
        }
    }

    public function test_personal_currency_change_waits_for_the_related_team_writer(): void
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
        $personal->forceFill(['currency_code' => 'VND'])->save();
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Concurrency fixture']);
        app(TeamScopeService::class)->addAcceptedMember($team, $member);
        $revision = (int) $team->fresh()->data_revision;

        config(['database.connections.currency_writer' => $config]);
        $writer = DB::connection('currency_writer');
        $writer->beginTransaction();
        $writer->table('finance_scopes')->where('id', $team->id)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            app(ScopeCurrencySettings::class)->changeEmptyScope($personal, $member, 0, 'USD');
            $this->fail('A Team writer holding its scope lock must block the Personal currency change.');
        } catch (QueryException $e) {
            $this->assertSame(1205, $e->errorInfo[1]);
        } finally {
            $writer->commit();
        }
        $this->assertSame('VND', $personal->fresh()->currency_code);
        app(ScopeCurrencySettings::class)->changeEmptyScope($personal, $member, 0, 'USD');
        $this->assertSame('USD', $personal->fresh()->currency_code);
        $this->assertSame(1, (int) $personal->fresh()->settings_version);
        $this->assertSame($revision, (int) $team->fresh()->data_revision);
    }
}
