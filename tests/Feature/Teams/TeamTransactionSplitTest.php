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
use App\Models\TeamSettlementPayment;
use App\Models\TeamTransactionSplit;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Teams\TeamScopeService;
use App\Services\Teams\TeamSettlementService;
use App\Services\Teams\TeamTransactionSplitService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TeamTransactionSplitTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_transaction_forms_reject_obsolete_scope_settings(): void
    {
        $fixture = $this->teamFinanceFixture();
        $team = $fixture['team'];
        $transaction = $fixture['transaction'];
        $base = '/teams/'.$team->code.'/transactions';
        $payload = ['account_id' => $transaction->account_id, 'sub_category_id' => $transaction->sub_category_id,
            'type' => 'expense', 'name' => 'Old team form', 'amount' => '100', 'transaction_date' => '2026-07-05'];
        DB::table('finance_scopes')->where('id', $team->id)->update(['settings_version' => 1]);
        $this->actingAs($fixture['owner'])->postJson($base, [...$payload, 'scope_settings_version' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->putJson($base.'/'.$transaction->id, [...$payload, 'scope_settings_version' => 0, 'split_version' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('scope_settings_version');
        $this->assertNotSame('Old team form', $transaction->fresh()->name);
        $injected = false;
        DB::listen(function ($query) use (&$injected, $team): void {
            if ($injected || ! str_contains(strtolower($query->sql), 'finance_scopes')) return;
            if (! collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS))->contains(
                fn ($frame) => ($frame['function'] ?? null) === 'teamReadSnapshot')) return;
            $active = \Inertia\Inertia::getShared('activeScope');
            if (! is_array($active) || ($active['kind'] ?? null) !== 'team' || (int) ($active['id'] ?? 0) !== (int) $team->id) return;
            $active['settingsVersion'] = 0;
            \Inertia\Inertia::share('activeScope', $active);
            $injected = true;
        });
        $this->get($base)->assertOk()->assertInertia(fn ($page) => $page->where('activeScope.settingsVersion', 1));
        $this->assertTrue($injected);
        $this->put($base.'/'.$transaction->id, [...$payload, 'name' => 'Fresh team form', 'scope_settings_version' => 1, 'split_version' => 0])
            ->assertSessionHasNoErrors();
        $this->assertSame('Fresh team form', $transaction->fresh()->name);
    }

    public function test_split_mutations_are_versioned_and_blocked_during_scope_change(): void
    {
        $fixture = $this->teamFinanceFixture();
        $service = app(TeamTransactionSplitService::class);
        $team = $fixture['team'];
        $baseline = (int) $team->fresh()->data_revision;
        $split = $service->replaceSplits($fixture['transaction'], [
            'enabled' => true, 'mode' => 'equal', 'participant_ids' => [$fixture['memberA']->id],
        ], $fixture['owner'])->firstOrFail();
        $this->assertSame($baseline + 1, (int) $team->fresh()->data_revision);
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'split-fence-test', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $team->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $team->id)->update(['active_change_id' => $run]);
        foreach ([
            fn () => $service->replaceSplits($fixture['transaction'], ['enabled' => false], $fixture['owner']),
            fn () => $service->waive($split, $fixture['owner']),
            fn () => $service->voidPendingSplits($fixture['transaction'], $fixture['owner']),
        ] as $write) {
            try {
                $write();
                $this->fail('Split mutation must be fenced.');
            } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
            $this->assertSame(TeamTransactionSplit::STATUS_PENDING, $split->fresh()->status);
        }
    }

    public function test_split_rejects_transaction_without_historical_currency(): void
    {
        $fixture = $this->teamFinanceFixture();
        $transaction = $fixture['transaction'];
        DB::table('transactions')->where('id', $transaction->id)->update(['currency_snapshot' => null]);
        $this->expectException(ValidationException::class);
        app(TeamTransactionSplitService::class)->replaceSplits($transaction->fresh(), [
            'enabled' => true, 'mode' => 'equal', 'participant_ids' => [$fixture['memberA']->id],
        ], $fixture['owner']);
    }

    public function test_phase_five_settlement_schema_and_money_casts_are_available(): void
    {
        $this->assertTrue(Schema::hasColumns('team_transaction_splits', [
            'transaction_id',
            'finance_scope_id',
            'member_user_id',
            'amount',
            'status',
            'team_member_settlement_id',
        ]));
        $this->assertTrue(Schema::hasColumns('team_settlement_batches', [
            'finance_scope_id',
            'period_start',
            'period_end',
            'status',
            'closed_by_user_id',
            'closed_at',
        ]));
        $this->assertTrue(Schema::hasColumns('team_member_settlements', [
            'batch_id',
            'finance_scope_id',
            'member_user_id',
            'amount_due',
            'amount_paid',
            'status',
        ]));
        $this->assertTrue(Schema::hasColumns('team_settlement_payments', [
            'settlement_id',
            'finance_scope_id',
            'member_user_id',
            'amount',
            'team_payment_transaction_id',
            'personal_transaction_id',
            'status',
            'initiated_by_user_id',
        ]));

        $this->assertSame('12.345', (new TeamTransactionSplit(['amount' => '12.345']))->amount);
        $this->assertSame('12.345', (new TeamMemberSettlement(['amount_due' => '12.345']))->amount_due);
        $this->assertSame('12.345', (new TeamSettlementPayment(['amount' => '12.345']))->amount);
        $this->assertInstanceOf(TeamSettlementBatch::class, new TeamSettlementBatch);
    }

    public function test_equal_split_prioritizes_creator_and_uses_currency_minor_units(): void
    {
        $fixture = $this->teamFinanceFixture();
        $participants = [$fixture['memberA']->id, $fixture['memberB']->id, $fixture['owner']->id];
        $service = app(TeamTransactionSplitService::class);
        $input = ['enabled' => true, 'mode' => 'equal', 'participant_ids' => $participants];
        $vnd = $service->replaceSplits($fixture['transaction'], $input, $fixture['owner']);
        $this->assertSame(['33.000', '33.000', '34.000'], $vnd->pluck('amount')->all());
        $secondVnd = $fixture['transaction']->replicate();
        $secondVnd->amount = '101';
        $secondVnd->save();
        $vndTwoRemainders = $service->replaceSplits($secondVnd, $input, $fixture['owner']);
        $this->assertSame(['34.000', '33.000', '34.000'], $vndTwoRemainders->pluck('amount')->all());

        $usdTransaction = $this->usdTransaction($fixture);
        $usdTransaction->amount = '1.00';
        $usdTransaction->save();
        $usd = $service->replaceSplits($usdTransaction, $input, $fixture['owner']);
        $this->assertSame(['0.330', '0.330', '0.340'], $usd->pluck('amount')->all());
    }

    public function test_equal_split_rejects_amount_too_small_to_give_every_member_a_positive_share(): void
    {
        $fixture = $this->teamFinanceFixture();
        $fixture['transaction']->update(['amount' => '1']);
        $this->expectException(ValidationException::class);
        app(TeamTransactionSplitService::class)->replaceSplits($fixture['transaction'], [
            'enabled' => true, 'mode' => 'equal', 'participant_ids' => [$fixture['memberA']->id, $fixture['memberB']->id],
        ], $fixture['owner']);
    }

    public function test_direct_custom_split_rejects_fractional_vnd(): void
    {
        $fixture = $this->teamFinanceFixture();
        $this->expectException(ValidationException::class);
        app(TeamTransactionSplitService::class)->replaceSplits($fixture['transaction'], [
            'enabled' => true, 'mode' => 'custom', 'participant_ids' => [$fixture['memberA']->id, $fixture['memberB']->id],
            'amounts' => [$fixture['memberA']->id => '50.5', $fixture['memberB']->id => '49.5'],
        ], $fixture['owner']);
    }

    public function test_direct_custom_split_rejects_fractional_usd_cent(): void
    {
        $fixture = $this->teamFinanceFixture();
        $transaction = $this->usdTransaction($fixture);
        $transaction->amount = '10.00';
        $transaction->save();
        $this->expectException(ValidationException::class);
        app(TeamTransactionSplitService::class)->replaceSplits($transaction, [
            'enabled' => true, 'mode' => 'custom', 'participant_ids' => [$fixture['memberA']->id, $fixture['memberB']->id],
            'amounts' => [$fixture['memberA']->id => '5.001', $fixture['memberB']->id => '4.999'],
        ], $fixture['owner']);
    }

    public function test_equal_split_is_optional_and_only_creates_pending_rows_for_selected_participants(): void
    {
        $fixture = $this->teamFinanceFixture();
        $transactionCount = Transaction::query()->count();

        $disabled = app(TeamTransactionSplitService::class)->replaceSplits(
            $fixture['transaction'],
            ['enabled' => false],
            $fixture['owner'],
        );

        $this->assertCount(0, $disabled);
        $this->assertSame($transactionCount, Transaction::query()->count());

        $splits = app(TeamTransactionSplitService::class)->replaceSplits(
            $fixture['transaction'],
            [
                'enabled' => true,
                'mode' => 'equal',
                'participant_ids' => [
                    $fixture['memberA']->id,
                    $fixture['memberB']->id,
                    $fixture['memberC']->id,
                ],
            ],
            $fixture['owner'],
        );

        $this->assertSame(
            [
                $fixture['memberA']->id,
                $fixture['memberB']->id,
                $fixture['memberC']->id,
            ],
            $splits->pluck('member_user_id')->all(),
        );
        $this->assertSame(['34.000', '33.000', '33.000'], $splits->pluck('amount')->all());
        $this->assertSame(
            [TeamTransactionSplit::STATUS_PENDING],
            $splits->pluck('status')->unique()->values()->all(),
        );
        $this->assertDatabaseMissing('team_transaction_splits', [
            'transaction_id' => $fixture['transaction']->id,
            'member_user_id' => $fixture['owner']->id,
        ]);
        $this->assertSame($transactionCount, Transaction::query()->count());
    }

    public function test_voided_team_transaction_retains_split_history_and_is_not_in_open_settlements(): void
    {
        $fixture = $this->teamFinanceFixture();
        $splits = app(TeamTransactionSplitService::class)->replaceSplits($fixture['transaction'], [
            'enabled' => true, 'mode' => 'equal', 'participant_ids' => [$fixture['memberA']->id],
        ], $fixture['owner']);
        $splitId = $splits->first()->id;
        $team = $fixture['team'];
        $transaction = $fixture['transaction'];

        $this->actingAs($fixture['owner'])->delete("/teams/{$team->code}/transactions/{$transaction->id}")
            ->assertSessionHasNoErrors();
        $this->assertSoftDeleted('transactions', ['id' => $transaction->id]);
        $this->assertDatabaseHas('team_transaction_splits', ['id' => $splitId, 'transaction_id' => $transaction->id, 'status' => 'voided']);
        $revision = DB::table('team_transaction_split_revisions')->where('transaction_id', $transaction->id)->orderByDesc('version')->first();
        $this->assertSame('void', $revision->action);
        $this->assertSame('pending', json_decode($revision->before_state, true, flags: JSON_THROW_ON_ERROR)[0]['status']);
        $this->assertSame('voided', json_decode($revision->after_state, true, flags: JSON_THROW_ON_ERROR)[0]['status']);
        $this->get("/teams/{$team->code}/transactions")->assertInertia(fn ($page) => $page
            ->where('items.data.0.id', $transaction->id)->where('items.data.0.is_voided', true)
            ->where('summary.expense_total', '0.000'));
        $settlementService = app(TeamSettlementService::class);
        $preview = $settlementService->preview($team, '2026-07-01', '2026-07-31', $fixture['owner']);
        $batch = $settlementService->closeBatch($team, '2026-07-01', '2026-07-31', $fixture['owner'], $preview['token']);
        $this->assertSame(0, $batch->memberSettlements()->count());
    }

    public function test_team_transaction_in_a_closed_settlement_cannot_be_voided(): void
    {
        $fixture = $this->teamFinanceFixture();
        $split = app(TeamTransactionSplitService::class)->replaceSplits($fixture['transaction'], [
            'enabled' => true, 'mode' => 'equal', 'participant_ids' => [$fixture['memberA']->id],
        ], $fixture['owner'])->firstOrFail();
        $settlementService = app(TeamSettlementService::class);
        $preview = $settlementService->preview($fixture['team'], '2026-07-01', '2026-07-31', $fixture['owner']);
        $settlementService->closeBatch($fixture['team'], '2026-07-01', '2026-07-31', $fixture['owner'], $preview['token']);
        $team = $fixture['team'];
        $transaction = $fixture['transaction'];
        $this->actingAs($fixture['owner'])->delete("/teams/{$team->code}/transactions/{$transaction->id}")
            ->assertSessionHasErrors('transaction');
        $this->assertNotSoftDeleted('transactions', ['id' => $transaction->id]);
        $this->assertSame(TeamTransactionSplit::STATUS_INCLUDED, $split->fresh()->status);
    }

    public function test_custom_and_select_all_split_modes_use_active_team_members_only(): void
    {
        $fixture = $this->teamFinanceFixture();

        $customSplits = app(TeamTransactionSplitService::class)->replaceSplits(
            $fixture['transaction'],
            [
                'enabled' => true,
                'mode' => 'custom',
                'participant_ids' => [$fixture['memberA']->id, $fixture['memberB']->id],
                'amounts' => [
                    $fixture['memberA']->id => '60.000',
                    $fixture['memberB']->id => '40.000',
                ],
            ],
            $fixture['owner'],
        );

        $this->assertSame(['60.000', '40.000'], $customSplits->pluck('amount')->all());
        $this->assertDatabaseMissing('team_transaction_splits', [
            'transaction_id' => $fixture['transaction']->id,
            'member_user_id' => $fixture['memberC']->id,
        ]);

        app(TeamScopeService::class)->removeMember($fixture['team'], $fixture['memberC'], $fixture['owner']);

        $allActiveSplits = app(TeamTransactionSplitService::class)->replaceSplits(
            $fixture['transaction'],
            [
                'enabled' => true,
                'mode' => 'equal',
                'select_all' => true,
            ],
            $fixture['owner'],
        );

        $this->assertSame(
            [
                $fixture['owner']->id,
                $fixture['memberA']->id,
                $fixture['memberB']->id,
            ],
            $allActiveSplits->pluck('member_user_id')->sort()->values()->all(),
        );
        $this->assertFalse($allActiveSplits->contains('member_user_id', $fixture['memberC']->id));
    }

    public function test_split_rejects_invalid_participants_duplicates_and_incorrect_custom_total(): void
    {
        $fixture = $this->teamFinanceFixture();
        $outsider = User::factory()->create();

        foreach ([
            [
                'enabled' => true,
                'mode' => 'equal',
                'participant_ids' => [$outsider->id],
            ],
            [
                'enabled' => true,
                'mode' => 'equal',
                'participant_ids' => [$fixture['memberA']->id, $fixture['memberA']->id],
            ],
            [
                'enabled' => true,
                'mode' => 'custom',
                'participant_ids' => [$fixture['memberA']->id, $fixture['memberB']->id],
                'amounts' => [
                    $fixture['memberA']->id => '20.000',
                    $fixture['memberB']->id => '30.000',
                ],
            ],
        ] as $input) {
            try {
                app(TeamTransactionSplitService::class)->replaceSplits(
                    $fixture['transaction'],
                    $input,
                    $fixture['owner'],
                );
                $this->fail('Expected invalid split input to be rejected.');
            } catch (ValidationException) {
                $this->assertSame(0, TeamTransactionSplit::query()->where('transaction_id', $fixture['transaction']->id)->count());
            }
        }
    }

    public function test_pending_split_can_be_waived_but_included_split_cannot_be_replaced(): void
    {
        $fixture = $this->teamFinanceFixture();
        $service = app(TeamTransactionSplitService::class);
        $split = $service->replaceSplits(
            $fixture['transaction'],
            [
                'enabled' => true,
                'mode' => 'equal',
                'participant_ids' => [$fixture['memberA']->id],
            ],
            $fixture['owner'],
        )->firstOrFail();

        $service->waive($split, $fixture['owner'], 'KhÃ´ng tham gia pháº§n chi phÃ­ nÃ y.');

        $this->assertSame(TeamTransactionSplit::STATUS_WAIVED, $split->fresh()->status);
        $this->assertSame('KhÃ´ng tham gia pháº§n chi phÃ­ nÃ y.', $split->fresh()->note);

        $split->forceFill(['status' => TeamTransactionSplit::STATUS_INCLUDED])->save();

        $this->expectException(ValidationException::class);

        $service->replaceSplits(
            $fixture['transaction'],
            ['enabled' => false],
            $fixture['owner'],
        );
    }

    public function test_split_revisions_preserve_before_and_after_for_replace_waive_and_disable(): void
    {
        $fixture = $this->teamFinanceFixture();
        $service = app(TeamTransactionSplitService::class);
        $first = $service->replaceSplits($fixture['transaction'], [
            'enabled' => true, 'mode' => 'equal', 'participant_ids' => [$fixture['memberA']->id],
        ], $fixture['owner'])->firstOrFail();
        $service->waive($first, $fixture['owner'], 'Exempt');
        $service->replaceSplits($fixture['transaction'], [
            'enabled' => true, 'mode' => 'equal', 'participant_ids' => [$fixture['memberB']->id],
        ], $fixture['owner']);
        $service->replaceSplits($fixture['transaction'], ['enabled' => false], $fixture['owner']);

        $revisions = DB::table('team_transaction_split_revisions')
            ->where('transaction_id', $fixture['transaction']->id)->orderBy('version')->get();
        $this->assertSame([1, 2, 3, 4], $revisions->pluck('version')->all());
        $this->assertSame(['replace', 'waive', 'replace', 'disable'], $revisions->pluck('action')->all());
        $waived = json_decode($revisions[1]->after_state, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('waived', $waived[0]['status']);
        $this->assertSame('Exempt', $waived[0]['note']);
        $beforeReplace = json_decode($revisions[2]->before_state, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($fixture['memberA']->id, $beforeReplace[0]['member_user_id']);
        $this->assertSame('waived', $beforeReplace[0]['status']);
        $this->assertSame([], json_decode($revisions[3]->after_state, true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame($fixture['owner']->id, $revisions[3]->actor_user_id);
        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/transactions")
            ->assertOk()->assertInertia(fn ($page) => $page
            ->where('items.data.0.team_split_revisions.0.version', 4)
            ->where('items.data.0.team_split_revisions.1.before_state.0.status', 'waived')
            ->where('items.data.0.team_split_revisions.0.actor.id', $fixture['owner']->id));
    }

    /**
     * @return array{
     *     owner: User,
     *     memberA: User,
     *     memberB: User,
     *     memberC: User,
     *     team: FinanceScope,
     *     transaction: Transaction
     * }
     */
    private function teamFinanceFixture(): array
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $memberA = User::factory()->create(['status' => 'active']);
        $memberB = User::factory()->create(['status' => 'active']);
        $memberC = User::factory()->create(['status' => 'active']);
        $teamService = app(TeamScopeService::class);
        $team = $teamService->createTeam($owner, ['name' => 'Team Settlement']);

        foreach ([$memberA, $memberB, $memberC] as $member) {
            $teamService->addAcceptedMember($team, $member);
        }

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
            'name' => 'Hoáº¡t Ä‘á»™ng',
            'type' => 'expense',
        ]);
        $role = Role::query()->where('finance_scope_id', $team->id)->where('name', 'team-owner')->firstOrFail();
        RoleCategoryPermission::create(['role_id' => $role->id, 'category_id' => $category->id]);
        $subCategory = SubCategory::create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'category_id' => $category->id,
            'name' => 'ThuÃª sÃ¢n',
        ]);
        $transaction = Transaction::create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'account_id' => $account->id,
            'sub_category_id' => $subCategory->id,
            'global_sub_category_id' => $subCategory->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Chi phÃ­ sá»± kiá»‡n',
            'amount' => '100.000',
            'transaction_date' => '2026-07-05',
        ]);

        return compact('owner', 'memberA', 'memberB', 'memberC', 'team', 'transaction');
    }

    private function usdTransaction(array $fixture): Transaction
    {
        $service = app(TeamScopeService::class);
        $team = $service->createTeam($fixture['owner'], ['name' => 'USD Team', 'currency' => 'USD']);
        foreach ([$fixture['memberA'], $fixture['memberB'], $fixture['memberC']] as $member) {
            $service->addAcceptedMember($team, $member);
        }
        $account = Account::create(['created_by_user_id' => $fixture['owner']->id, 'finance_scope_id' => $team->id,
            'name' => 'USD', 'currency' => 'USD', 'opening_balance' => '0']);
        $category = Category::create(['finance_scope_id' => $team->id, 'name' => 'USD expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $category->id, 'name' => 'USD split']);
        $transaction = $fixture['transaction']->replicate();
        $transaction->finance_scope_id = $team->id;
        $transaction->account_id = $account->id;
        $transaction->sub_category_id = $leaf->id;

        return $transaction;
    }
}
