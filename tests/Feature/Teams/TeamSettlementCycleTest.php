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

    public function test_close_rejects_mixed_team_even_when_period_has_no_splits(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Mixed currency']);
        foreach (['VND', 'USD'] as $currency) {
            Account::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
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
        $this->assertDatabaseCount('team_settlement_batches', 1);
        $this->assertDatabaseCount('team_member_settlements', 2);
        $this->assertSame(3, TeamTransactionSplit::query()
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

        $this->assertDatabaseCount('team_settlement_batches', 0);
        $this->assertDatabaseCount('team_member_settlements', 0);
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
        $this->assertDatabaseCount('team_settlement_batches', 0);
        $this->assertDatabaseCount('team_member_settlements', 0);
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

        $account = Account::create([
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
        return Transaction::create([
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
