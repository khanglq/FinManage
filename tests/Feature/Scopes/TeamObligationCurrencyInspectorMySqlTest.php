<?php

namespace Tests\Feature\Scopes;

use App\Models\TeamMemberSettlement;
use App\Models\TeamSettlementBatch;
use App\Models\User;
use App\Services\Scopes\TeamObligationCurrencyInspector;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TeamObligationCurrencyInspectorMySqlTest extends TestCase
{
    public function test_current_inspection_reads_committed_changes_after_an_old_snapshot(): void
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
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Currency current read fixture', 'currency' => 'VND']);
        $batch = TeamSettlementBatch::create(['finance_scope_id' => $team->id,
            'period_start' => '2026-07-01', 'period_end' => '2026-07-31', 'currency' => 'VND',
            'status' => TeamSettlementBatch::STATUS_CLOSED, 'closed_by_user_id' => $owner->id, 'closed_at' => now()]);
        $settlement = TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $member->id, 'amount_due' => '100', 'amount_paid' => '0', 'status' => 'open']);
        config(['database.connections.basis_current_writer' => $config]);
        $other = DB::connection('basis_current_writer');
        $inspector = app(TeamObligationCurrencyInspector::class);

        DB::beginTransaction();
        try {
            $before = $inspector->inspect($team, 'VND');
            $this->assertSame('100.000', $before['evidence']['settlements'][0]['amount_due']);
            $other->table('team_member_settlements')->where('id', $settlement->id)->update(['amount_due' => '101']);
            $stale = $inspector->inspect($team, 'VND');
            $this->assertSame('100.000', $stale['evidence']['settlements'][0]['amount_due']);
            $current = $inspector->inspect($team, 'VND', current: true);
            $this->assertSame('101.000', $current['evidence']['settlements'][0]['amount_due']);
        } finally {
            DB::rollBack();
        }
    }
}
