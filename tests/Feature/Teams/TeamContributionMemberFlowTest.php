<?php

namespace Tests\Feature\Teams;

use App\Enums\FinanceOperationStatus;
use App\Enums\FinanceOperationTransactionRole;
use App\Enums\TeamContributionEntryMode;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\TeamContribution;
use App\Models\TeamFinanceSetting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Teams\TeamContributionService;
use App\Services\Teams\TeamContributionSettingService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class TeamContributionMemberFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_mysql_contribution_conversion_locks_both_scopes_against_writers(): void
    {
        if (getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_DATABASE') !== 'finmanage_p01_test') {
            $this->markTestSkipped('Requires the approved local MySQL test database.');
        }
        $config = config('database.connections.mysql');
        if ($config['host'] !== '127.0.0.1' || (string) $config['port'] !== '3306'
            || ! empty($config['url']) || ! empty($config['unix_socket'])
            || DB::selectOne('select database() as name')->name !== 'finmanage_p01_test') {
            throw new \RuntimeException('Wrong test database.');
        }
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$account, $category] = $this->personalDimensions($member);
        $operation = app(TeamContributionService::class)->submitFromPersonal($member, $team, [
            'idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $account->id,
            'personal_sub_category_id' => $category->id, 'amount' => '100', 'contributed_at' => '2026-07-06',
        ]);
        DB::commit();
        DB::beginTransaction();
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)->create($team->fresh(), $owner, 'USD', '0.04');
        config(['database.connections.contribution_conversion_writer' => $config]);
        $other = DB::connection('contribution_conversion_writer');
        $other->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $blocked = [];
        $armed = true;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use (&$armed, &$blocked, $other, $team, $account): void {
            if (! $armed || ! preg_match('/^update .?transactions/i', $event->sql)) return;
            $armed = false;
            foreach (['team' => $team->id, 'personal' => $account->finance_scope_id] as $side => $id) {
                try {
                    $other->table('finance_scopes')->where('id', $id)->increment('data_revision');
                    $blocked[$side] = false;
                } catch (\Illuminate\Database\QueryException $error) {
                    if ((int) $error->errorInfo[1] !== 1205) throw $error;
                    $blocked[$side] = true;
                }
            }
        });
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'contribution-fence-'.Str::uuid());
        $this->assertSame(['team' => true, 'personal' => true], $blocked);
        $this->assertSame('4.000', $operation->teamContribution->fresh()->amount);
        $this->assertSame(FinanceOperationStatus::PendingConfirmation, $operation->fresh()->status);
        DB::commit();
        DB::beginTransaction();
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $personal = FinanceScope::findOrFail($account->finance_scope_id);
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)->create($personal, $member, 'USD', '0.05');
        $blocked = [];
        $armed = true;
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm($preview['preview_id'], $member, 'contribution-reverse-fence-'.Str::uuid());
        $this->assertSame(['team' => true, 'personal' => true], $blocked);
        $this->assertSame('4.000', $operation->teamContribution->fresh()->amount);
    }

    public function test_contribution_converts_both_orders_preserving_status_and_rolls_back_on_failure(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$account, $category] = $this->personalDimensions($member);
        $service = app(TeamContributionService::class);
        $make = fn ($amount) => $service->submitFromPersonal($member, $team, [
            'idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $account->id,
            'personal_sub_category_id' => $category->id, 'amount' => $amount, 'contributed_at' => '2026-07-06',
        ]);
        $pending = $make('100');
        $confirmed = $service->confirm($owner, $team, $make('50'));
        $rejected = $service->reject($owner, $team, $make('25'), 'Not received');
        $personal = FinanceScope::findOrFail($account->finance_scope_id);
        $registry = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class);
        $publisher = app(\App\Services\Scopes\CurrencyChangePublisher::class);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $preview = $registry->create($team->fresh(), $owner, 'USD', '0.04');
        $this->assertSame([], $preview['exceptions']);
        $armed = true;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use (&$armed): void {
            if ($armed && preg_match('/^update .?team_contributions/i', $event->sql)) {
                $armed = false;
                throw new \RuntimeException('Injected contribution conversion failure');
            }
        });
        try {
            $publisher->confirm($preview['preview_id'], $owner, 'contribution-rollback');
            $this->fail('A failure must roll back the full Team conversion.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Injected contribution conversion failure', $error->getMessage());
        } finally {
            $armed = false;
        }
        $this->assertSame('VND', $team->fresh()->currency_code);
        $this->assertSame('100.000', $pending->teamContribution->fresh()->amount);
        $this->assertDatabaseMissing('migration_runs', ['run_key' => 'contribution-rollback']);
        $publisher->confirm($preview['preview_id'], $owner, 'contribution-rollback');
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = $registry->create($personal->fresh(), $member, 'USD', '0.05');
        $this->assertSame([], $preview['exceptions']);
        $publisher->confirm($preview['preview_id'], $member, 'contribution-personal-second');
        foreach ([$pending, $confirmed, $rejected] as $operation) {
            $teamLeg = $operation->transactionLinks->firstWhere('role', FinanceOperationTransactionRole::TeamInflow)->transaction;
            $personalLeg = $operation->transactionLinks->firstWhere('role', FinanceOperationTransactionRole::PersonalOutflow)->transaction;
            $this->assertTrue(app(\App\Services\Scopes\ContributionCurrencyProof::class)->matches($teamLeg->fresh(), $personalLeg->fresh()));
        }
        $this->assertSame(FinanceOperationStatus::Confirmed, $service->confirm($owner, $team->fresh(), $pending)->status);
        $this->assertSame(FinanceOperationStatus::Confirmed, $service->confirm($owner, $team->fresh(), $confirmed)->status);
        $this->assertSame(FinanceOperationStatus::Rejected, $service->reject($owner, $team->fresh(), $rejected, 'Not received')->status);
    }

    public function test_team_currency_conversion_preserves_contribution_legs_and_review(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$account, $category] = $this->personalDimensions($member);
        $service = app(TeamContributionService::class);
        $operation = $service->submitFromPersonal($member, $team, [
            'idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $account->id,
            'personal_sub_category_id' => $category->id, 'amount' => '100', 'contributed_at' => '2026-07-06',
        ]);
        $recorded = $service->recordByTeam($owner, $team, [
            'idempotency_key' => (string) Str::uuid(), 'contributor_user_id' => $member->id,
            'amount' => '50', 'contributed_at' => '2026-07-06',
        ]);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)->create($team, $owner, 'USD', '0.04');
        $this->assertSame([], $preview['exceptions']);
        $publisher = app(\App\Services\Scopes\CurrencyChangePublisher::class);
        $publisher->confirm($preview['preview_id'], $owner, 'p04c24-team');
        $publisher->confirm($preview['preview_id'], $owner, 'p04c24-team');
        $personalLeg = $operation->transactionLinks->firstWhere('role', FinanceOperationTransactionRole::PersonalOutflow)->transaction;
        $teamLeg = $operation->transactionLinks->firstWhere('role', FinanceOperationTransactionRole::TeamInflow)->transaction;
        $this->assertSame('100.000', $personalLeg->fresh()->amount);
        $this->assertSame('4.000', $teamLeg->fresh()->amount);
        $this->assertSame('4.000', $operation->teamContribution->fresh()->amount);
        $this->assertSame('2.000', $recorded->teamContribution->fresh()->amount);
        $this->assertSame(FinanceOperationStatus::Confirmed, $service->confirm($owner, $team->fresh(), $operation)->status);
    }

    public function test_pending_contribution_allows_personal_currency_conversion_then_team_review(): void
    {
        \App\Models\Setting::query()->updateOrCreate(
            ['user_id' => null, 'key' => 'application'], ['value' => ['currency' => 'VND']]
        );
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$account, $category] = $this->personalDimensions($member);
        $service = app(TeamContributionService::class);
        $operation = $service->submitFromPersonal($member, $team, [
            'idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $account->id,
            'personal_sub_category_id' => $category->id, 'amount' => '100', 'contributed_at' => '2026-07-06',
        ]);
        $personal = FinanceScope::findOrFail($account->finance_scope_id);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\PersonalObligationCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)->create($personal, $member, 'USD', '0.04');
        $this->assertSame([], $preview['exceptions']);
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm($preview['preview_id'], $member, 'p04c24-personal');
        $personalLeg = $operation->transactionLinks->firstWhere('role', FinanceOperationTransactionRole::PersonalOutflow)->transaction;
        $teamLeg = $operation->transactionLinks->firstWhere('role', FinanceOperationTransactionRole::TeamInflow)->transaction;
        $this->assertSame('4.000', $personalLeg->fresh()->amount);
        $this->assertSame('100.000', $teamLeg->fresh()->amount);
        $this->assertSame(FinanceOperationStatus::Confirmed, $service->confirm($owner, $team, $operation)->status);
        $this->app->instance(\App\Services\Scopes\CurrencyChangeEngine::class,
            new \App\Services\Scopes\TeamSettlementCurrencyChangeEngine());
        $preview = app(\App\Services\Scopes\CurrencyChangePreviewRegistry::class)->create($team->fresh(), $owner, 'USD', '0.05');
        $this->assertSame([], $preview['exceptions']);
        app(\App\Services\Scopes\CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'p04c24-team-second');
        $this->assertSame('5.000', $teamLeg->fresh()->amount);
        $this->assertSame('4.000', $personalLeg->fresh()->amount);
        $this->assertSame(FinanceOperationStatus::Confirmed, $service->confirm($owner, $team->fresh(), $operation)->status);
    }

    public function test_personal_contribution_list_uses_the_personal_transaction_amount_and_currency(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$account, $category] = $this->personalDimensions($member);
        $operation = app(TeamContributionService::class)->submitFromPersonal($member, $team, [
            'idempotency_key' => (string) Str::uuid(),
            'personal_account_id' => $account->id,
            'personal_sub_category_id' => $category->id,
            'amount' => '100',
            'contributed_at' => '2026-07-06',
        ]);
        $personal = $operation->transactionLinks->firstWhere('role', FinanceOperationTransactionRole::PersonalOutflow)->transaction;
        DB::table('transactions')->where('id', $personal->id)->update(['amount' => '4', 'currency_snapshot' => 'USD']);
        $this->actingAs($member)->get('/personal/finance/contributions')
            ->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
                ->where('contributions.data.0.amount', '4.000')
                ->where('contributions.data.0.currency', 'USD'));
        $this->actingAs($owner)->get("/teams/{$team->code}/contributions")
            ->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
                ->where('contributions.data.0.amount', '100.000')
                ->where('contributions.data.0.currency', 'VND'));
    }

    public function test_contribution_rejects_when_initiator_is_the_only_reviewer(): void
    {
        [$team, $owner] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$account, $category] = $this->personalDimensions($owner);
        $key = (string) Str::uuid();

        try {
            app(TeamContributionService::class)->submitFromPersonal($owner, $team, [
                'idempotency_key' => $key,
                'personal_account_id' => $account->id,
                'personal_sub_category_id' => $category->id,
                'amount' => '100',
                'contributed_at' => '2026-07-06',
            ]);
            $this->fail('A contribution requires another eligible reviewer.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('team_id', $exception->errors());
        }

        $this->assertDatabaseMissing('finance_operations', ['idempotency_key' => $key]);
    }

    public function test_member_contribution_rejects_different_account_currencies_without_creating_legs(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$personalAccount, $personalExpense] = $this->personalDimensions($member);
        DB::table('accounts')->where('id', $personalAccount->id)->update(['currency' => 'USD']);

        try {
            app(TeamContributionService::class)->submitFromPersonal($member, $team, [
                'idempotency_key' => (string) Str::uuid(),
                'personal_account_id' => $personalAccount->id,
                'personal_sub_category_id' => $personalExpense->id,
                'amount' => '100',
                'contributed_at' => '2026-07-06',
            ]);
            $this->fail('A contribution must not exchange currencies implicitly.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('personal_account_id', $exception->errors());
        }

        $this->assertDatabaseCount('finance_operations', 0);
        $this->assertDatabaseCount('team_contributions', 0);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_member_contribution_rejects_fractional_vnd(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$account, $category] = $this->personalDimensions($member);
        try {
            app(TeamContributionService::class)->submitFromPersonal($member, $team, [
                'idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $account->id,
                'personal_sub_category_id' => $category->id, 'amount' => '100.5', 'contributed_at' => '2026-07-06',
            ]);
            $this->fail('Fractional VND must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount', $exception->errors());
        }
        $this->assertDatabaseCount('finance_operations', 0);
    }

    public function test_member_contribution_rejects_fractional_usd_cent(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$account, $category] = $this->personalDimensions($member);
        $teamAccountId = TeamFinanceSetting::query()->where('finance_scope_id', $team->id)->value('default_contribution_account_id');
        DB::table('accounts')->whereIn('id', [$account->id, $teamAccountId])->update(['currency' => 'USD']);
        try {
            app(TeamContributionService::class)->submitFromPersonal($member, $team, [
                'idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $account->id,
                'personal_sub_category_id' => $category->id, 'amount' => '1.001', 'contributed_at' => '2026-07-06',
            ]);
            $this->fail('Fractions of a USD cent must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount', $exception->errors());
        }
        $this->assertDatabaseCount('finance_operations', 0);
    }

    public function test_member_personal_flow_creates_operation_and_two_transaction_legs_atomically(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$personalAccount, $personalExpense] = $this->personalDimensions($member);

        $operation = app(TeamContributionService::class)->submitFromPersonal($member, $team, [
            'idempotency_key' => (string) Str::uuid(),
            'personal_account_id' => $personalAccount->id,
            'personal_sub_category_id' => $personalExpense->id,
            'amount' => '500000.000',
            'contributed_at' => '2026-07-06',
            'description' => 'Đóng quỹ tháng 7',
        ]);

        $this->assertSame(FinanceOperationStatus::PendingConfirmation, $operation->status);
        $this->assertSame(TeamContributionEntryMode::MemberPersonal, $operation->teamContribution->entry_mode);
        $this->assertSame($team->id, $operation->teamContribution->finance_scope_id);
        $this->assertSame($member->id, $operation->teamContribution->contributor_user_id);
        $this->assertSame('500000.000', $operation->teamContribution->amount);

        $links = $operation->transactionLinks->keyBy(fn ($link) => $link->role->value);
        $this->assertCount(2, $links);

        $personalTransaction = $links[FinanceOperationTransactionRole::PersonalOutflow->value]->transaction;
        $teamTransaction = $links[FinanceOperationTransactionRole::TeamInflow->value]->transaction;

        $this->assertSame($personalAccount->finance_scope_id, $personalTransaction->finance_scope_id);
        $this->assertSame('expense', $personalTransaction->type);
        $this->assertSame('settled', $personalTransaction->status);
        $this->assertSame($team->id, $teamTransaction->finance_scope_id);
        $this->assertSame('income', $teamTransaction->type);
        $this->assertSame('pending_confirmation', $teamTransaction->status);
        $this->assertSame('VND', $personalTransaction->currency_snapshot);
        $this->assertSame('VND', $teamTransaction->currency_snapshot);
        $this->assertSame($operation->reference, $personalTransaction->reference);
        $this->assertSame($operation->reference, $teamTransaction->reference);
        $this->assertSame($personalExpense->id, $personalTransaction->sub_category_id);
        $this->assertSame($team->id, $teamTransaction->subCategory->finance_scope_id);
        foreach ([$personalTransaction, $teamTransaction] as $leg) {
            $this->assertNull($leg->global_sub_category_id);
            $this->assertNull($leg->project_sub_category_id);
        }
    }

    public function test_missing_team_settings_creates_no_partial_records(): void
    {
        [$team, , $member] = $this->teamWithMember();
        [$personalAccount, $personalExpense] = $this->personalDimensions($member);

        try {
            app(TeamContributionService::class)->submitFromPersonal($member, $team, [
                'idempotency_key' => (string) Str::uuid(),
                'personal_account_id' => $personalAccount->id,
                'personal_sub_category_id' => $personalExpense->id,
                'amount' => '100.000',
                'contributed_at' => '2026-07-06',
            ]);
            $this->fail('Expected invalid contribution settings.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('finance_operations', 0);
            $this->assertDatabaseCount('team_contributions', 0);
            $this->assertDatabaseCount('finance_operation_transactions', 0);
            $this->assertDatabaseCount('transactions', 0);
        }
    }

    public function test_member_flow_rejects_personal_dimensions_from_another_owner(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        $other = User::factory()->create(['status' => 'active']);
        [$foreignAccount, $foreignExpense] = $this->personalDimensions($other);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);

        app(TeamContributionService::class)->submitFromPersonal($member, $team, [
            'idempotency_key' => (string) Str::uuid(),
            'personal_account_id' => $foreignAccount->id,
            'personal_sub_category_id' => $foreignExpense->id,
            'amount' => '100.000',
            'contributed_at' => '2026-07-06',
        ]);
    }

    public function test_member_flow_is_idempotent_and_rejects_same_key_with_different_core_input(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$personalAccount, $personalExpense] = $this->personalDimensions($member);
        $key = (string) Str::uuid();
        $input = [
            'idempotency_key' => $key,
            'personal_account_id' => $personalAccount->id,
            'personal_sub_category_id' => $personalExpense->id,
            'amount' => '100.000',
            'contributed_at' => '2026-07-06',
        ];

        $first = app(TeamContributionService::class)->submitFromPersonal($member, $team, $input);
        $second = app(TeamContributionService::class)->submitFromPersonal($member, $team, $input);

        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('finance_operations', 1);
        $this->assertDatabaseCount('transactions', 2);

        $this->expectException(ConflictHttpException::class);

        app(TeamContributionService::class)->submitFromPersonal($member, $team, [
            ...$input,
            'amount' => '101.000',
        ]);
    }

    public function test_member_flow_preserves_large_decimal_amount_without_float_precision_loss(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$personalAccount, $personalExpense] = $this->personalDimensions($member);
        $contributionAmounts = [];
        $transactionAmounts = [];
        Event::listen(
            'eloquent.creating: '.TeamContribution::class,
            function (TeamContribution $contribution) use (&$contributionAmounts): void {
                $contributionAmounts[] = $contribution->getAttributes()['amount'];
            },
        );
        Event::listen(
            'eloquent.creating: '.Transaction::class,
            function (Transaction $transaction) use (&$transactionAmounts): void {
                $transactionAmounts[] = $transaction->getAttributes()['amount'];
            },
        );

        app(TeamContributionService::class)->submitFromPersonal($member, $team, [
            'idempotency_key' => (string) Str::uuid(),
            'personal_account_id' => $personalAccount->id,
            'personal_sub_category_id' => $personalExpense->id,
            'amount' => '900719925474099',
            'contributed_at' => '2026-07-06',
        ]);

        $this->assertSame(['900719925474099.000'], $contributionAmounts);
        $this->assertSame(
            ['900719925474099.000', '900719925474099.000'],
            $transactionAmounts,
        );
    }

    public function test_personal_contribution_http_resolves_repeated_midnight_automatically(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$account, $category] = $this->personalDimensions($member);
        DB::table('finance_scopes')->where('id', $account->finance_scope_id)->update(['business_timezone' => 'America/Havana']);
        $input = ['idempotency_key' => (string) Str::uuid(), 'team_id' => $team->id,
            'personal_account_id' => $account->id, 'personal_sub_category_id' => $category->id,
            'amount' => '100', 'contributed_at' => '2020-11-01'];
        $this->actingAs($member)->postJson('/personal/finance/contributions', [...$input,
            'date_resolutions' => ['contributed_at' => ['time' => '00:00:00', 'offset_seconds' => -10000]]])
            ->assertUnprocessable()->assertJsonValidationErrors('contributed_at');
        $this->assertDatabaseCount('finance_operations', 0);
        $this->actingAs($member)->postJson('/personal/finance/contributions', $input)->assertRedirect();
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'team_contribution',
            'instant_utc' => '2020-11-01 04:00:00.000000', 'origin_offset_seconds' => -14400, 'source_kind' => 'auto_local']);
        $this->postJson('/personal/finance/contributions', $input)->assertRedirect();
        $this->assertDatabaseCount('finance_operations', 1);
    }

    public function test_personal_contribution_uses_selected_repeated_midnight_for_both_scopes_and_replay(): void
    {
        [$team, $owner, $member] = $this->teamWithMember();
        $this->configureTeamDefaults($team, $owner);
        [$account, $category] = $this->personalDimensions($member);
        DB::table('finance_scopes')->where('id', $account->finance_scope_id)->update(['business_timezone' => 'America/Havana']);
        DB::table('finance_scopes')->where('id', $team->id)->update(['business_timezone' => 'Asia/Ho_Chi_Minh']);
        $input = [
            'idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $account->id,
            'personal_sub_category_id' => $category->id, 'amount' => '100', 'contributed_at' => '2020-11-01',
            'date_resolutions' => ['contributed_at' => ['time' => '00:00:00', 'offset_seconds' => -18000]],
        ];
        $service = app(TeamContributionService::class);
        $operation = $service->submitFromPersonal($member, $team, $input);
        $this->assertSame($operation->id, $service->submitFromPersonal($member, $team, $input)->id);
        $this->assertCount(2, $operation->transactionLinks);
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'team_contribution',
            'entity_id' => $operation->teamContribution->id, 'instant_utc' => '2020-11-01 05:00:00.000000',
            'origin_offset_seconds' => -18000, 'source_kind' => 'explicit_local']);
        foreach ($operation->transactionLinks as $link) {
            $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'transaction', 'entity_id' => $link->transaction_id,
                'instant_utc' => '2020-11-01 05:00:00.000000', 'origin_offset_seconds' => -18000]);
        }
        $this->assertDatabaseCount('finance_operations', 1);
        $input['date_resolutions']['contributed_at']['offset_seconds'] = -14400;
        $this->expectException(ConflictHttpException::class);
        $service->submitFromPersonal($member, $team, $input);
    }

    /**
     * @return array{FinanceScope, User, User}
     */
    private function teamWithMember(): array
    {
        $this->seed(PermissionSeeder::class);

        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $team = app(TeamScopeService::class)->createTeam($owner, ['name' => 'Contribution Team']);
        app(TeamScopeService::class)->addAcceptedMember($team, $member, 'team-member');

        return [$team, $owner, $member];
    }

    private function configureTeamDefaults(FinanceScope $team, User $owner): void
    {
        $account = $this->account($team, $owner);
        $subCategory = $this->subCategory($team, 'income');

        Role::query()->where('finance_scope_id', $team->id)->get()->each(
            fn ($role) => RoleCategoryPermission::query()->firstOrCreate([
                'role_id' => $role->id, 'category_id' => $subCategory->category_id,
            ]),
        );

        app(TeamContributionSettingService::class)->update(
            $team,
            $owner,
            $account->id,
            $subCategory->id,
        );
    }

    /**
     * @return array{Account, SubCategory}
     */
    private function personalDimensions(User $user): array
    {
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);

        return [
            $this->account($scope, $user),
            $this->subCategory($scope, 'expense'),
        ];
    }

    private function account(FinanceScope $scope, User $creator): Account
    {
        return Account::query()->create([
            'created_by_user_id' => $creator->id,
            'finance_scope_id' => $scope->id,
            'name' => 'Cash '.uniqid(),
            'opening_balance' => '0.000',
            'type' => 'cash',
            'currency' => 'VND',
            'is_active' => true,
        ]);
    }

    private function subCategory(FinanceScope $scope, string $type): SubCategory
    {
        $category = Category::query()->create([
            'finance_scope_id' => $scope->id,
            'name' => ucfirst($type).' Category '.uniqid(),
            'type' => $type,
            'is_active' => true,
        ]);

        return SubCategory::query()->create([
            'finance_scope_id' => $scope->id,
            'category_id' => $category->id,
            'depth' => 0,
            'path' => '/',
            'name' => ucfirst($type).' Sub '.uniqid(),
            'is_active' => true,
        ]);
    }
}
