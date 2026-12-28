<?php

namespace Tests\Feature\Teams;

use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\TeamMemberSettlement;
use App\Models\TeamSettlementBatch;
use App\Models\TeamTransactionSplit;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Teams\TeamScopeService;
use App\Services\Teams\TeamSettlementService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TeamSettlementCycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_settlement_preview_automatically_anchors_repeated_midnight_and_replays(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Automatic DST settlement', 'business_timezone' => 'America/Havana']);
        $service = app(TeamSettlementService::class);
        $preview = $service->preview($team, '2020-11-01', '2020-11-02', $owner, 0, true);
        $batch = $service->closeBatch($team, '2020-11-01', '2020-11-02', $owner, $preview['token']);
        $this->assertDatabaseHas('scope_time_anchors', ['scope_id' => $team->id, 'entity_type' => 'team_settlement_batch',
            'entity_id' => $batch->id, 'field_key' => 'period_start', 'source_kind' => 'auto_local',
            'origin_offset_seconds' => -14400, 'instant_utc' => '2020-11-01 04:00:00.000000']);
        $this->assertSame($batch->id, $service->closeBatch($team, '2020-11-01', '2020-11-02', $owner, $preview['token'])->id);
    }

    public function test_settlement_preview_binds_explicit_repeated_midnight_to_close_and_replay(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'DST settlement', 'business_timezone' => 'America/Havana']);
        $service = app(TeamSettlementService::class);
        $choices = ['period_start' => ['time' => '00:00:00', 'offset_seconds' => -18000]];
        try {
            $service->preview($team, '2020-11-01', '2020-11-02', $owner, 0, true,
                ['period_start' => ['time' => '00:00:00', 'offset_seconds' => 0]]);
            $this->fail('An invalid offset must be rejected before preview.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('period_start', $error->errors());
        }
        $this->assertSame(0, $team->teamSettlementBatches()->count());
        $preview = $service->preview($team, '2020-11-01', '2020-11-02', $owner, 0, true, $choices);
        $other = $service->preview($team, '2020-11-01', '2020-11-02', $owner, 0, true,
            ['period_start' => ['time' => '00:00:00', 'offset_seconds' => -14400]]);
        $batch = $service->closeBatch($team, '2020-11-01', '2020-11-02', $owner, $preview['token']);
        $this->assertDatabaseHas('scope_time_anchors', ['scope_id' => $team->id, 'entity_type' => 'team_settlement_batch',
            'entity_id' => $batch->id, 'field_key' => 'period_start', 'source_kind' => 'explicit_local',
            'origin_offset_seconds' => -18000, 'instant_utc' => '2020-11-01 05:00:00.000000']);
        $this->assertSame($batch->id, $service->closeBatch($team, '2020-11-01', '2020-11-02', $owner, $preview['token'])->id);
        try {
            $service->closeBatch($team, '2020-11-01', '2020-11-02', $owner, $other['token']);
            $this->fail('Different offset must not replay the existing batch.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('preview', $error->errors());
        }
        $this->assertSame(1, $team->teamSettlementBatches()->count());
    }

    public function test_close_rejects_mixed_team_even_when_period_has_no_splits(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Mixed currency']);
        $team->update(['currency_code' => null]); // Legacy mixed-currency data.
        foreach (['VND', 'USD'] as $currency) {
            \Tests\Support\LegacyCurrencyFixture::account(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
                'name' => $currency, 'opening_balance' => '0', 'currency' => $currency]);
        }
        try {
            app(TeamSettlementService::class)->preview($team, '2026-07-01', '2026-07-31', $owner);
            $this->fail('Mixed currency must block closing even an empty period.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('currency', $error->errors());
        }
        $this->assertSame(0, $team->teamSettlementBatches()->count());
    }

    public function test_closing_an_empty_new_team_does_not_fix_its_currency(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Empty currency']);
        $batch = $this->closePeriod($team, '2026-07-01', '2026-07-31', $owner);
        $this->assertSame('closed', $batch->status);
        $this->assertSame(0, $batch->memberSettlements()->count());
        $this->assertArrayNotHasKey('currency', $team->fresh()->metadata ?? []);
    }

    public function test_close_batch_groups_pending_splits_by_member_without_creating_finance_transactions(): void
    {
        $fixture = $this->settlementFixture();
        $transactionCount = Transaction::query()->count();

        $batch = $this->closePeriod(
            $fixture['team'],
            '2026-07-01',
            '2026-07-31',
            $fixture['owner'],
        );

        $this->assertSame('closed', $batch->status);
        $this->assertSame('2026-07-01', $batch->period_start->toDateString());
        $this->assertSame('2026-07-31', $batch->period_end->toDateString());
        $this->assertSame($fixture['owner']->id, $batch->closed_by_user_id);
        $this->assertNotNull($batch->closed_at);
        $this->assertSame($transactionCount, Transaction::query()->count());

        $settlements = TeamMemberSettlement::query()
            ->where('batch_id', $batch->id)
            ->orderBy('member_user_id')
            ->get();

        $this->assertCount(2, $settlements);
        $this->assertSame(
            [
                $fixture['memberA']->id => '70.000',
                $fixture['memberB']->id => '30.000',
            ],
            $settlements->pluck('amount_due', 'member_user_id')->all(),
        );
        $this->assertSame(['open'], $settlements->pluck('status')->unique()->values()->all());

        foreach ($fixture['includedSplitIds'] as $splitId) {
            $split = TeamTransactionSplit::query()->findOrFail($splitId);

            $this->assertSame(TeamTransactionSplit::STATUS_INCLUDED, $split->status);
            $this->assertNotNull($split->team_member_settlement_id);
        }

        $this->assertSame(
            TeamTransactionSplit::STATUS_WAIVED,
            TeamTransactionSplit::query()->findOrFail($fixture['waivedSplitId'])->status,
        );
        $this->assertSame(
            TeamTransactionSplit::STATUS_PENDING,
            TeamTransactionSplit::query()->findOrFail($fixture['outOfPeriodSplitId'])->status,
        );
    }

    public function test_settlement_preview_and_close_replay_wait_for_team_scope_change(): void
    {
        $fixture = $this->settlementFixture();
        $team = $fixture['team'];
        $owner = $fixture['owner'];
        $service = app(TeamSettlementService::class);
        $preview = $service->preview($team, '2026-07-01', '2026-07-31', $owner);
        $batch = $service->closeBatch($team, '2026-07-01', '2026-07-31', $owner, $preview['token']);
        $revision = (int) $team->fresh()->data_revision;
        $run = \Illuminate\Support\Facades\DB::table('migration_runs')->insertGetId(['run_key' => 'settlement-fence',
            'run_type' => 'timezone', 'status' => 'applying', 'rule_version' => '1', 'scope_id' => $team->id,
            'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $team->id)->update(['active_change_id' => $run]);
        foreach ([
            fn () => $service->preview($team, '2026-08-01', '2026-08-31', $owner),
            fn () => $service->closeBatch($team, '2026-07-01', '2026-07-31', $owner, $preview['token']),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Settlement preview and replay must wait for the scope change.');
            } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
        }
        $this->assertSame($revision, (int) $team->fresh()->data_revision);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $team->id)->update(['active_change_id' => null]);
        $this->assertSame($batch->id, $service->closeBatch($team, '2026-07-01', '2026-07-31', $owner, $preview['token'])->id);
        $this->assertSame($revision, (int) $team->fresh()->data_revision);
    }

    public function test_settlement_preview_is_stale_after_team_timezone_settings_change(): void
    {
        $fixture = $this->settlementFixture();
        $service = app(TeamSettlementService::class);
        $preview = $service->preview($fixture['team'], '2026-07-01', '2026-07-31', $fixture['owner']);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $fixture['team']->id)
            ->update(['business_timezone' => 'America/Los_Angeles', 'settings_version' => \Illuminate\Support\Facades\DB::raw('settings_version + 1')]);
        try {
            $service->closeBatch($fixture['team'], '2026-07-01', '2026-07-31', $fixture['owner'], $preview['token']);
            $this->fail('A settlement preview must be refreshed after the team timezone changes.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('preview', $exception->errors());
        }
        $this->assertSame(0, $fixture['team']->teamSettlementBatches()->count());
        $this->assertSame(0, $fixture['team']->teamMemberSettlements()->count());
    }

    public function test_closed_settlement_replay_returns_original_batch_after_timezone_projection_changes(): void
    {
        $fixture = $this->settlementFixture();
        $team = $fixture['team'];
        $owner = $fixture['owner'];
        $service = app(TeamSettlementService::class);
        $preview = $service->preview($team, '2026-07-01', '2026-07-31', $owner);
        $batch = $service->closeBatch($team, '2026-07-01', '2026-07-31', $owner, $preview['token']);
        \Illuminate\Support\Facades\DB::table('team_settlement_batches')->where('id', $batch->id)
            ->update(['period_start' => '2026-06-30', 'period_end' => '2026-07-30']);
        \Illuminate\Support\Facades\DB::table('finance_scopes')->where('id', $team->id)
            ->update(['business_timezone' => 'America/Los_Angeles', 'settings_version' => \Illuminate\Support\Facades\DB::raw('settings_version + 1')]);
        $revision = (int) $team->fresh()->data_revision;

        $replay = $service->closeBatch($team, '2026-07-01', '2026-07-31', $owner, $preview['token']);
        $this->assertSame($batch->id, $replay->id);
        $this->assertSame('2026-06-30', $replay->period_start->toDateString());
        $this->assertSame(1, $fixture['team']->teamSettlementBatches()->count());
        $this->assertSame($revision, (int) $team->fresh()->data_revision);
    }

    public function test_closed_settlement_replay_rechecks_current_category_grants(): void
    {
        $fixture = $this->settlementFixture();
        $team = $fixture['team'];
        $owner = $fixture['owner'];
        $service = app(TeamSettlementService::class);
        $preview = $service->preview($team, '2026-07-01', '2026-07-31', $owner);
        $service->closeBatch($team, '2026-07-01', '2026-07-31', $owner, $preview['token']);
        $role = Role::query()->where('finance_scope_id', $team->id)->where('name', 'team-owner')->firstOrFail();
        RoleCategoryPermission::query()->where('role_id', $role->id)->delete();

        try {
            $service->closeBatch($team, '2026-07-01', '2026-07-31', $owner, $preview['token']);
            $this->fail('A replay must not bypass current category grants.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('preview', $exception->errors());
        }
    }

    public function test_close_batch_is_idempotent_and_does_not_include_splits_twice(): void
    {
        $fixture = $this->settlementFixture();
        $service = app(TeamSettlementService::class);
        $preview = $service->preview($fixture['team'], '2026-07-01', '2026-07-31', $fixture['owner']);

        $first = $service->closeBatch(
            $fixture['team'],
            '2026-07-01',
            '2026-07-31',
            $fixture['owner'],
            $preview['token'],
        );
        $second = $service->closeBatch(
            $fixture['team'],
            '2026-07-01',
            '2026-07-31',
            $fixture['owner'],
            $preview['token'],
        );

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, $fixture['team']->teamSettlementBatches()->count());
        $this->assertSame(2, $fixture['team']->teamMemberSettlements()->count());
        $this->assertSame(3, TeamTransactionSplit::query()
            ->where('finance_scope_id', $fixture['team']->id)
            ->where('status', TeamTransactionSplit::STATUS_INCLUDED)
            ->count());
    }

    public function test_non_manager_cannot_close_team_settlement_batch(): void
    {
        $fixture = $this->settlementFixture();

        $this->expectException(ValidationException::class);

        app(TeamSettlementService::class)->preview(
            $fixture['team'],
            '2026-07-01',
            '2026-07-31',
            $fixture['memberA'],
        );
    }

    public function test_close_batch_rejects_mixed_currency_without_changing_splits(): void
    {
        $fixture = $this->settlementFixture();
        $split = TeamTransactionSplit::query()->findOrFail($fixture['includedSplitIds'][2]);
        $split->transaction()->update(['currency_snapshot' => 'USD']);

        try {
            app(TeamSettlementService::class)->preview(
                $fixture['team'], '2026-07-01', '2026-07-31', $fixture['owner'],
            );
            $this->fail('A settlement cycle must not add different currencies.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('currency', $exception->errors());
        }

        $this->assertSame(0, $fixture['team']->teamSettlementBatches()->count());
        $this->assertSame(0, $fixture['team']->teamMemberSettlements()->count());
        $this->assertSame(3, TeamTransactionSplit::query()
            ->whereIn('id', $fixture['includedSplitIds'])
            ->where('status', TeamTransactionSplit::STATUS_PENDING)->count());
    }

    public function test_close_batch_rejects_fractional_legacy_vnd_split(): void
    {
        $fixture = $this->settlementFixture();
        TeamTransactionSplit::query()->whereKey($fixture['includedSplitIds'][0])->update(['amount' => '40.500']);
        try {
            app(TeamSettlementService::class)->preview($fixture['team'], '2026-07-01', '2026-07-31', $fixture['owner']);
            $this->fail('Fractional VND must not be included in a settlement.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('currency', $exception->errors());
        }
        $this->assertSame(0, $fixture['team']->teamSettlementBatches()->count());
        $this->assertSame(0, $fixture['team']->teamMemberSettlements()->count());
    }

    /**
     * @return array{
     *     owner: User,
     *     memberA: User,
     *     memberB: User,
     *     team: FinanceScope,
     *     includedSplitIds: list<int>,
     *     waivedSplitId: int,
     *     outOfPeriodSplitId: int
     * }
     */
    private function settlementFixture(): array
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $memberA = User::factory()->create(['status' => 'active']);
        $memberB = User::factory()->create(['status' => 'active']);
        $teamService = app(TeamScopeService::class);
        $team = $teamService->createTeam($owner, ['name' => 'Settlement Team']);
        $teamService->addAcceptedMember($team, $memberA);
        $teamService->addAcceptedMember($team, $memberB);

        $account = \Tests\Support\LegacyCurrencyFixture::account([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'name' => 'Team Wallet',
            'currency' => 'VND',
            'opening_balance' => '0.000',
        ]);
        $category = Category::create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'name' => 'Team Expense',
            'type' => 'expense',
        ]);
        $role = Role::query()->where('finance_scope_id', $team->id)->where('name', 'team-owner')->firstOrFail();
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        $subCategory = SubCategory::create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'category_id' => $category->id,
            'name' => 'Event',
        ]);

        $transactionA = $this->transaction($team, $owner, $account, $subCategory, '2026-07-05', '70.000');
        $transactionB = $this->transaction($team, $owner, $account, $subCategory, '2026-07-20', '30.000');
        $outOfPeriodTransaction = $this->transaction($team, $owner, $account, $subCategory, '2026-08-05', '10.000');
        $this->transaction($team, $owner, $account, $subCategory, '2026-07-21', '5.000');

        $splitA1 = $this->split($transactionA, $team, $memberA, '40.000');
        $splitA2 = $this->split($transactionA, $team, $memberB, '30.000');
        $splitB = $this->split($transactionB, $team, $memberA, '30.000');
        $waived = $this->split($transactionB, $team, $memberB, '1.000', TeamTransactionSplit::STATUS_WAIVED);
        $outOfPeriod = $this->split($outOfPeriodTransaction, $team, $memberA, '10.000');

        return [
            'owner' => $owner,
            'memberA' => $memberA,
            'memberB' => $memberB,
            'team' => $team,
            'includedSplitIds' => [$splitA1->id, $splitA2->id, $splitB->id],
            'waivedSplitId' => $waived->id,
            'outOfPeriodSplitId' => $outOfPeriod->id,
        ];
    }

    private function transaction(
        FinanceScope $team,
        User $owner,
        Account $account,
        SubCategory $subCategory,
        string $date,
        string $amount,
    ): Transaction {
        return \Tests\Support\LegacyCurrencyFixture::transaction([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'global_sub_category_id' => $subCategory->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Team expense '.$date,
            'amount' => $amount,
            'transaction_date' => $date,
        ]);
    }

    private function closePeriod(FinanceScope $team, string $start, string $end, User $owner): TeamSettlementBatch
    {
        $service = app(TeamSettlementService::class);
        $preview = $service->preview($team, $start, $end, $owner);

        return $service->closeBatch($team, $start, $end, $owner, $preview['token']);
    }

    private function split(
        Transaction $transaction,
        FinanceScope $team,
        User $member,
        string $amount,
        string $status = TeamTransactionSplit::STATUS_PENDING,
    ): TeamTransactionSplit {
        return TeamTransactionSplit::create([
            'transaction_id' => $transaction->id,
            'finance_scope_id' => $team->id,
            'member_user_id' => $member->id,
            'amount' => $amount,
            'status' => $status,
            'created_by_user_id' => $team->owner_user_id,
        ]);
    }
}
