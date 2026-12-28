<?php

namespace Tests\Feature\Scopes;

use App\Models\Account;
use App\Models\Category;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\TeamMemberSettlement;
use App\Models\TeamSettlementBatch;
use App\Models\TeamTransactionSplit;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\TeamSettlementBasisWriter;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TeamSettlementBasisWriterMySqlTest extends TestCase
{
    public function test_related_scope_lock_blocks_basis_creation_without_partial_write(): void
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
        $member = User::factory()->create(['status' => 'active']);
        $teams = app(TeamScopeService::class);
        $team = $teams->createTeam($owner, ['name' => 'Basis lock fixture', 'currency' => 'VND']);
        $teams->addAcceptedMember($team, $member);
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $personal->forceFill(['currency_code' => 'VND'])->save();
        $account = Account::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'name' => 'Basis lock wallet', 'currency' => 'VND', 'opening_balance' => '0']);
        $category = Category::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'name' => 'Basis lock expense', 'type' => 'expense']);
        RoleCategoryPermission::firstOrCreate(['role_id' => $teams->roleForKey($team, 'team-owner')->id, 'category_id' => $category->id]);
        $subCategory = SubCategory::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'category_id' => $category->id, 'name' => 'Basis lock category']);
        $expense = Transaction::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'account_id' => $account->id, 'sub_category_id' => $subCategory->id, 'global_sub_category_id' => $subCategory->id,
            'type' => 'expense', 'status' => 'settled', 'name' => 'Basis expense', 'amount' => '100', 'transaction_date' => '2026-07-10']);
        $batch = TeamSettlementBatch::create(['finance_scope_id' => $team->id, 'period_start' => '2026-07-01',
            'period_end' => '2026-07-31', 'currency' => 'VND', 'status' => 'closed', 'closed_by_user_id' => $owner->id, 'closed_at' => now()]);
        $settlement = TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $member->id, 'amount_due' => '100', 'amount_paid' => '0', 'status' => 'open']);
        TeamTransactionSplit::create(['transaction_id' => $expense->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $member->id, 'team_member_settlement_id' => $settlement->id,
            'created_by_user_id' => $owner->id, 'amount' => '100', 'status' => 'included']);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'basis-lock-'.Str::uuid(),
            'run_type' => 'currency_change', 'status' => 'applying', 'rule_version' => 'currency-1',
            'scope_id' => $team->id, 'started_by_user_id' => $owner->id, 'created_at' => now(), 'updated_at' => now()]);

        config(['database.connections.basis_lock_writer' => $config]);
        $other = DB::connection('basis_lock_writer');
        $other->beginTransaction();
        $other->table('finance_scopes')->where('id', $personal->id)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            DB::transaction(fn () => app(TeamSettlementBasisWriter::class)->createLegacy($settlement->id, $team, $personal, $run));
            $this->fail('A related Personal writer must block basis creation.');
        } catch (QueryException $error) {
            $this->assertSame(1205, $error->errorInfo[1]);
        } finally {
            $other->commit();
        }
        $this->assertSame(0, DB::table('team_settlement_currency_bases')->where('settlement_id', $settlement->id)->count());
        $id = DB::transaction(fn () => app(TeamSettlementBasisWriter::class)->createLegacy($settlement->id, $team, $personal, $run));
        $this->assertSame($id, DB::transaction(fn () => app(TeamSettlementBasisWriter::class)->createLegacy($settlement->id, $team, $personal, $run)));
        $this->assertSame(1, DB::table('team_settlement_currency_bases')->where('settlement_id', $settlement->id)->count());
    }
}
