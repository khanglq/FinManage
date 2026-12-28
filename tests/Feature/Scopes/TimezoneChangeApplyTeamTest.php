<?php

namespace Tests\Feature\Scopes;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\TeamMemberSettlement;
use App\Models\TeamSettlementBatch;
use App\Models\TeamTransactionSplit;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\RolePermissionService;
use App\Services\Scopes\TimezoneChangeApplyTeam;
use App\Services\Scopes\TimezoneChangePreviewRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TimezoneChangeApplyTeamTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_change_projects_closed_period_and_preserves_published_snapshot(): void
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = FinanceScope::create(['type' => 'team', 'owner_user_id' => $owner->id, 'name' => 'Timezone team',
            'code' => 'TIMEZONE-TEAM', 'status' => 'active', 'business_timezone' => 'Asia/Ho_Chi_Minh', 'currency_code' => 'VND']);
        FinanceScopeMember::create(['finance_scope_id' => $team->id, 'user_id' => $owner->id, 'status' => 'active']);
        $role = Role::create(['finance_scope_id' => $team->id, 'name' => 'timezone-team-owner', 'guard_name' => 'web']);
        $role->givePermissionTo(['teams.update', 'transactions.view', 'accounts.view', 'teams.settlements.view', 'teams.settlements.manage']);
        app(PermissionProvider::class)->assignRole($owner, $team, $role->id);
        $category = Category::create(['finance_scope_id' => $team->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id, 'name' => 'Expense leaf']);
        app(RolePermissionService::class)->syncCategoryScope($role, [['type' => 'sub_category', 'id' => $leaf->id]]);
        $account = Account::create(['finance_scope_id' => $team->id, 'created_by_user_id' => $owner->id, 'name' => 'Team wallet', 'currency' => 'VND']);
        $transaction = Transaction::create(['finance_scope_id' => $team->id, 'created_by_user_id' => $owner->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Team transaction', 'amount' => '125', 'transaction_date' => '2026-12-17']);
        $batch = TeamSettlementBatch::create(['finance_scope_id' => $team->id, 'period_start' => '2026-12-01',
            'period_end' => '2026-12-31', 'currency' => 'VND', 'status' => 'closed', 'closed_by_user_id' => $owner->id, 'closed_at' => now()]);
        $settlement = TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $owner->id, 'amount_due' => '100', 'amount_paid' => '0', 'status' => 'open']);
        $split = TeamTransactionSplit::create(['transaction_id' => $transaction->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $owner->id, 'team_member_settlement_id' => $settlement->id, 'amount' => '100', 'status' => 'included']);
        $limited = User::factory()->create(['status' => 'active']);
        FinanceScopeMember::create(['finance_scope_id' => $team->id, 'user_id' => $limited->id, 'status' => 'active']);
        $limitedRole = Role::create(['finance_scope_id' => $team->id, 'name' => 'timezone-limited-member', 'guard_name' => 'web']);
        $limitedRole->givePermissionTo('teams.settlements.view');
        app(PermissionProvider::class)->assignRole($limited, $team, $limitedRole->id);
        $limitedSettlement = TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $limited->id, 'amount_due' => '25', 'amount_paid' => '0', 'status' => 'open']);
        TeamTransactionSplit::create(['transaction_id' => $transaction->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $limited->id, 'team_member_settlement_id' => $limitedSettlement->id, 'amount' => '25', 'status' => 'included']);
        DB::table('settlement_adjustments')->insert(['team_member_settlement_id' => $settlement->id, 'approved_by_user_id' => $owner->id,
            'amount' => '25', 'reason' => 'Test adjustment', 'idempotency_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        $operation = \App\Models\FinanceOperation::create(['type' => 'team_contribution', 'status' => 'confirmed',
            'reference' => 'timezone-team-contribution', 'initiated_by_user_id' => $owner->id, 'occurred_at' => now()]);
        $contribution = \App\Models\TeamContribution::create(['finance_operation_id' => $operation->id,
            'finance_scope_id' => $team->id, 'contributor_user_id' => $owner->id, 'entry_mode' => 'team_recorded',
            'amount' => '25', 'contributed_at' => '2026-12-17']);
        $anchors = DB::table('scope_time_anchors')->where('scope_id', $team->id)->orderBy('id')->get()->toArray();
        $preview = app(TimezoneChangePreviewRegistry::class)->create($team->fresh(), $owner, 'America/Los_Angeles');
        $result = app(TimezoneChangeApplyTeam::class)->confirm($preview['preview_id'], $owner, (string) Str::uuid());

        $this->assertSame('2026-11-30', $batch->fresh()->period_start->toDateString());
        $this->assertSame('2026-12-30', $batch->fresh()->period_end->toDateString());
        $this->assertSame('2026-12-16', $transaction->fresh()->transaction_date->toDateString());
        $this->assertSame('2026-12-16', $contribution->fresh()->contributed_at->toDateString());
        $this->assertEquals($anchors, DB::table('scope_time_anchors')->where('scope_id', $team->id)->orderBy('id')->get()->toArray());
        $item = DB::table('migration_items')->where('migration_run_id', $result['run_id'])->where('source_table', 'team_settlement_batches')
            ->where('source_key', (string) $batch->id)->first();
        $before = json_decode($item->before_data, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Asia/Ho_Chi_Minh', $before['published_snapshot']['timezone']);
        $this->assertSame('2026-12-01', substr($before['published_snapshot']['batch']['period_start'], 0, 10));
        $this->assertSame((int) $settlement->id, (int) $before['published_snapshot']['settlements'][0]['id']);
        $this->assertSame((int) $split->id, (int) $before['published_snapshot']['splits'][0]['id']);
        $this->assertSame('100.000', number_format((float) $before['published_snapshot']['settlements'][0]['amount_due'], 3, '.', ''));
        $this->actingAs($owner)->get('/teams/'.$team->code.'/settlements')->assertOk()->assertInertia(fn ($page) => $page
            ->where('settlements.0.timezone_history.0.timezone', 'Asia/Ho_Chi_Minh')
            ->where('settlements.0.timezone_history.0.period_start', '2026-12-01')
            ->where('settlements.0.timezone_history.0.period_end', '2026-12-31')
            ->where('settlements.0.timezone_history.0.amount_due', '100.000')
            ->where('settlements.0.timezone_history.0.effective_due', '125.000')
            ->where('settlements.0.timezone_history.0.adjustments.0.reason', 'Test adjustment')
            ->where('settlements.0.timezone_history.0.visible_splits.0.id', $split->id));
        $restricted = User::factory()->create(['status' => 'active']);
        FinanceScopeMember::create(['finance_scope_id' => $team->id, 'user_id' => $restricted->id, 'status' => 'active']);
        $restrictedRole = Role::create(['finance_scope_id' => $team->id, 'name' => 'timezone-restricted-manager', 'guard_name' => 'web']);
        $restrictedRole->givePermissionTo(['teams.settlements.view', 'teams.settlements.manage']);
        app(PermissionProvider::class)->assignRole($restricted, $team, $restrictedRole->id);
        $this->actingAs($restricted)->get('/teams/'.$team->code.'/settlements')->assertOk()->assertInertia(fn ($page) => $page->has('settlements', 0));
        $this->actingAs($limited)->get('/teams/'.$team->code.'/settlements')->assertOk()->assertInertia(fn ($page) => $page
            ->has('settlements', 1)->where('settlements.0.id', $limitedSettlement->id)
            ->where('settlements.0.timezone_history.0.amount_due', '25.000')
            ->has('settlements.0.timezone_history.0.visible_splits', 0));
        $back = app(TimezoneChangePreviewRegistry::class)->create($team->fresh(), $owner, 'Asia/Ho_Chi_Minh');
        app(TimezoneChangeApplyTeam::class)->confirm($back['preview_id'], $owner, (string) Str::uuid());
        $this->assertSame('2026-12-01', $batch->fresh()->period_start->toDateString());
        $this->assertSame('2026-12-17', $contribution->fresh()->contributed_at->toDateString());
        $this->assertEquals($anchors, DB::table('scope_time_anchors')->where('scope_id', $team->id)->orderBy('id')->get()->toArray());
        $this->actingAs($owner)->get('/teams/'.$team->code.'/settlements')->assertOk()->assertInertia(fn ($page) => $page
            ->has('settlements.0.timezone_history', 2)
            ->where('settlements.0.timezone_history.0.timezone', 'America/Los_Angeles')
            ->where('settlements.0.timezone_history.0.period_start', '2026-11-30')
            ->where('settlements.0.timezone_history.1.timezone', 'Asia/Ho_Chi_Minh')
            ->where('settlements.0.timezone_history.1.period_start', '2026-12-01'));
        // A closed period still needs its original zone even if both date projections are unchanged.
        $sameDates = app(TimezoneChangePreviewRegistry::class)->create($team->fresh(), $owner, 'Asia/Tokyo');
        $sameDatesResult = app(TimezoneChangeApplyTeam::class)->confirm($sameDates['preview_id'], $owner, (string) Str::uuid());
        $sameDatesItem = DB::table('migration_items')->where('migration_run_id', $sameDatesResult['run_id'])
            ->where('source_table', 'team_settlement_batches')->where('source_key', (string) $batch->id)->first();
        $this->assertNotNull($sameDatesItem);
        $sameDatesBefore = json_decode($sameDatesItem->before_data, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Asia/Ho_Chi_Minh', $sameDatesBefore['published_snapshot']['timezone']);
        $fault = app(TimezoneChangePreviewRegistry::class)->create($team->fresh(), $owner, 'America/Los_Angeles');
        $faultKey = (string) Str::uuid();
        $injected = false;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use (&$injected): void {
            if (! $injected && preg_match('/update [`"]?team_settlement_batches[`"]? set/i', $event->sql)) {
                $injected = true;
                throw new \RuntimeException('Injected team timezone fault');
            }
        });
        try {
            app(TimezoneChangeApplyTeam::class)->confirm($fault['preview_id'], $owner, $faultKey);
            $this->fail('A batch update failure must roll back all changes.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Injected team timezone fault', $exception->getMessage());
        }
        $this->assertTrue($injected);
        $this->assertSame('Asia/Tokyo', $team->fresh()->business_timezone);
        $this->assertSame('2026-12-01', $batch->fresh()->period_start->toDateString());
        $this->assertSame('2026-12-17', $contribution->fresh()->contributed_at->toDateString());
        $this->assertDatabaseMissing('migration_runs', ['run_key' => $faultKey]);
    }
}
