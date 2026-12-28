<?php

namespace Tests\Feature\Scopes;

use App\Models\Account;
use App\Models\Category;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\TeamSettlementBatch;
use App\Models\TeamTransactionSplit;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Scopes\CurrencyChangeEngine;
use App\Services\Scopes\CurrencyChangePreviewRegistry;
use App\Services\Scopes\CurrencyChangePublisher;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\TeamSplitCurrencyChangeEngine;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TeamSplitCurrencyConversionTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_splits_are_converted_once_with_audit_and_stable_rounding(): void
    {
        [$owner, $team, $account, $transactions, $splits] = $this->fixture();
        $this->app->instance(CurrencyChangeEngine::class, new TeamSplitCurrencyChangeEngine());
        $preview = app(CurrencyChangePreviewRegistry::class)->create($team, $owner, 'VND', '50');
        $this->assertSame([], $preview['exceptions']);
        $publisher = app(CurrencyChangePublisher::class);
        $result = $publisher->confirm($preview['preview_id'], $owner, 'team-split-convert');
        $this->assertSame('VND', $team->fresh()->currency_code);
        $this->assertSame('VND', $account->fresh()->currency);
        $this->assertSame('2.000', $transactions[0]->fresh()->amount);
        $this->assertSame('1.000', $transactions[1]->fresh()->amount);
        $this->assertSame(['1.000', '1.000', '0.000', '1.000'],
            array_map(fn ($split) => $split->fresh()->amount, $splits));
        $this->assertSame(['pending', 'pending', 'waived', 'voided'],
            array_map(fn ($split) => $split->fresh()->status, $splits));
        $this->assertSame(7, DB::table('migration_items')->where('migration_run_id', $result['run_id'])->count());
        $this->assertSame($result, $publisher->confirm($preview['preview_id'], $owner, 'team-split-convert'));
        $next = app(CurrencyChangePreviewRegistry::class)->create($team->fresh(), $owner, 'USD', '0.02');
        $this->assertSame([], $next['exceptions']);
        $second = $publisher->confirm($next['preview_id'], $owner, 'team-split-convert-again');
        $this->assertSame('USD', $team->fresh()->currency_code);
        $this->assertSame(['0.020', '0.020', '0.000', '0.020'],
            array_map(fn ($split) => $split->fresh()->amount, $splits));
        $zeroAudit = DB::table('migration_items')->where('migration_run_id', $second['run_id'])
            ->where('source_table', 'team_transaction_splits')->where('source_key', (string) $splits[2]->id)->sole();
        $this->assertEquals(0, json_decode($zeroAudit->before_data, true, flags: JSON_THROW_ON_ERROR)['amount']);
    }

    public function test_legacy_zero_split_without_a_conversion_audit_is_not_accepted(): void
    {
        [$owner, $team, $account, $transactions, $splits] = $this->fixture();
        DB::table('team_transaction_splits')->where('id', $splits[0]->id)->update(['amount' => '0']);
        DB::table('transactions')->where('id', $transactions[0]->id)->update(['amount' => '0.02']);
        $inspection = app(\App\Services\Scopes\TeamObligationCurrencyInspector::class)->inspect($team, 'USD');
        $this->assertFalse($inspection['valid']);
        $this->assertContains('split_unreconciled', array_column($inspection['issues'], 'code'));
        $this->assertSame([], $inspection['evidence']['zeroProofs']);
    }

    public function test_closed_batch_without_payments_keeps_open_obligation_and_converts_adjustments(): void
    {
        [$owner, $team, $account, $transactions, $splits] = $this->fixture();
        $batch = TeamSettlementBatch::create(['finance_scope_id' => $team->id, 'period_start' => '2026-07-01',
            'period_end' => '2026-07-31', 'currency' => 'USD', 'status' => 'closed',
            'closed_by_user_id' => $owner->id, 'closed_at' => now()]);
        $debt = \App\Models\TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $owner->id, 'amount_due' => '0.01', 'amount_paid' => '0', 'status' => 'open']);
        $splits[0]->update(['status' => 'included', 'team_member_settlement_id' => $debt->id]);
        foreach (['0.01', '-0.01'] as $amount) {
            DB::table('settlement_adjustments')->insert(['team_member_settlement_id' => $debt->id,
                'approved_by_user_id' => $owner->id, 'amount' => $amount, 'reason' => 'Fixture',
                'idempotency_key' => (string) \Illuminate\Support\Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->app->instance(CurrencyChangeEngine::class, new TeamSplitCurrencyChangeEngine());
        $preview = app(CurrencyChangePreviewRegistry::class)->create($team, $owner, 'VND', '50');
        $result = app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'team-batch-convert');
        $this->assertSame('VND', $team->fresh()->currency_code);
        $this->assertSame('VND', $batch->fresh()->currency);
        $this->assertSame('1.000', $debt->fresh()->amount_due);
        $this->assertSame('0.000', $debt->fresh()->amount_paid);
        $this->assertSame('open', $debt->fresh()->status);
        $this->assertSame(['1.000', '-1.000'], DB::table('settlement_adjustments')
            ->where('team_member_settlement_id', $debt->id)->orderBy('id')->pluck('amount')
            ->map(fn ($amount): string => (string) \Brick\Math\BigDecimal::of((string) $amount)->toScale(3))->all());
        $bases = DB::table('team_settlement_currency_bases')->where('settlement_id', $debt->id)->orderBy('version')->get();
        $this->assertCount(2, $bases);
        $this->assertSame('USD', $bases[0]->source_currency);
        $this->assertSame('0.010000000000000000', $bases[0]->source_remaining);
        $this->assertNull($bases[0]->personal_scope_id);
        $this->assertSame('VND', $bases[1]->team_currency);
        $this->assertEquals(1, $bases[1]->team_remaining);
        $this->assertSame((int) $bases[0]->id, (int) $bases[1]->previous_basis_id);
        $this->assertSame(11, DB::table('migration_items')->where('migration_run_id', $result['run_id'])->count());
        $history = DB::table('migration_items')->where('migration_run_id', $result['run_id'])
            ->where('source_table', 'team_transaction_splits')->where('source_key', (string) $splits[0]->id)->sole();
        $before = json_decode($history->before_data, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($debt->id, (int) $before['team_member_settlement_id']);
        $this->assertSame($transactions[0]->id, (int) $before['transaction_id']);
        $batchHistory = DB::table('migration_items')->where('migration_run_id', $result['run_id'])
            ->where('source_table', 'team_settlement_batches')->where('source_key', (string) $batch->id)->sole();
        $batchBefore = json_decode($batchHistory->before_data, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('2026-07-01', substr($batchBefore['period_start'], 0, 10));
        $this->assertSame('2026-07-31', substr($batchBefore['period_end'], 0, 10));
        $next = app(CurrencyChangePreviewRegistry::class)->create($team->fresh(), $owner, 'USD', '0.02');
        $this->assertSame([], $next['exceptions']);
        app(CurrencyChangePublisher::class)->confirm($next['preview_id'], $owner, 'team-batch-convert-again');
        $bases = DB::table('team_settlement_currency_bases')->where('settlement_id', $debt->id)->orderBy('version')->get();
        $this->assertCount(3, $bases);
        $this->assertSame('USD', $bases[2]->team_currency);
        $this->assertEquals(0.02, $bases[2]->team_remaining);
        $this->assertSame('0.010000000000000000', $bases[2]->source_remaining);
        $this->assertSame('open', $debt->fresh()->status);
        $this->assertSame('0.020', $debt->fresh()->amount_due);
    }

    public function test_team_conversion_keeps_linked_personal_scope_currency_and_ledger(): void
    {
        [$owner, $team, $account, $transactions, $splits] = $this->fixture();
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($owner);
        $personal->forceFill(['currency_code' => 'USD'])->save();
        $personalAccount = Account::create(['finance_scope_id' => $personal->id, 'created_by_user_id' => $owner->id,
            'name' => 'Personal USD', 'currency' => 'USD', 'opening_balance' => '10']);
        $personalRevision = (int) $personal->fresh()->data_revision;
        $batch = TeamSettlementBatch::create(['finance_scope_id' => $team->id, 'period_start' => '2026-07-01',
            'period_end' => '2026-07-31', 'currency' => 'USD', 'status' => 'closed',
            'closed_by_user_id' => $owner->id, 'closed_at' => now()]);
        $debt = \App\Models\TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $owner->id, 'amount_due' => '0.01', 'amount_paid' => '0', 'status' => 'open']);
        $splits[0]->update(['status' => 'included', 'team_member_settlement_id' => $debt->id]);
        $this->app->instance(CurrencyChangeEngine::class, new TeamSplitCurrencyChangeEngine());
        $preview = app(CurrencyChangePreviewRegistry::class)->create($team, $owner, 'VND', '50');
        app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'team-unpaid-personal-unchanged');
        $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $debt->id)->orderByDesc('version')->first();
        $this->assertSame('VND', $basis->team_currency);
        $this->assertEquals(1, $basis->team_remaining);
        $this->assertSame('USD', $basis->personal_currency);
        $this->assertEquals(0.01, $basis->personal_remaining);
        $this->assertSame('USD', $personal->fresh()->currency_code);
        $this->assertSame('USD', $personalAccount->fresh()->currency);
        $this->assertSame('10.000', $personalAccount->fresh()->opening_balance);
        $this->assertSame($personalRevision, (int) $personal->fresh()->data_revision);
        $this->assertSame('open', $debt->fresh()->status);
        $next = app(CurrencyChangePreviewRegistry::class)->create($team->fresh(), $owner, 'USD', '0.02');
        app(CurrencyChangePublisher::class)->confirm($next['preview_id'], $owner, 'team-unpaid-personal-unchanged-again');
        $latest = DB::table('team_settlement_currency_bases')->where('settlement_id', $debt->id)->orderByDesc('version')->first();
        $this->assertSame('USD', $latest->team_currency);
        $this->assertEquals(0.02, $latest->team_remaining);
        $this->assertEquals(0.01, $latest->personal_remaining);
        $this->assertSame('10.000', $personalAccount->fresh()->opening_balance);
        $this->assertSame($personalRevision, (int) $personal->fresh()->data_revision);
    }

    public function test_failure_after_split_write_rolls_back_accounts_transactions_and_basis(): void
    {
        [$owner, $team, $account, $transactions, $splits] = $this->fixture();
        $batch = TeamSettlementBatch::create(['finance_scope_id' => $team->id, 'period_start' => '2026-07-01',
            'period_end' => '2026-07-31', 'currency' => 'USD', 'status' => 'closed',
            'closed_by_user_id' => $owner->id, 'closed_at' => now()]);
        $debt = \App\Models\TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $owner->id, 'amount_due' => '0.01', 'amount_paid' => '0', 'status' => 'open']);
        $splits[0]->update(['status' => 'included', 'team_member_settlement_id' => $debt->id]);
        $this->app->instance(CurrencyChangeEngine::class, new TeamSplitCurrencyChangeEngine());
        $preview = app(CurrencyChangePreviewRegistry::class)->create($team, $owner, 'VND', '50');
        $armed = true;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $event) use (&$armed): void {
            if ($armed && preg_match('/^update .?team_transaction_splits/i', $event->sql)) {
                $armed = false;
                throw new \RuntimeException('Injected split failure');
            }
        });
        try {
            app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'team-batch-rollback');
            $this->fail('Injected failure must abort the conversion.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Injected split failure', $error->getMessage());
        } finally {
            $armed = false;
        }
        $this->assertSame('USD', $team->fresh()->currency_code);
        $this->assertSame('USD', $account->fresh()->currency);
        $this->assertSame('0.030', $transactions[0]->fresh()->amount);
        $this->assertSame('0.010', $splits[0]->fresh()->amount);
        $this->assertSame('USD', $batch->fresh()->currency);
        $this->assertSame(0, DB::table('team_settlement_currency_bases')->where('settlement_id', $debt->id)->count());
        $this->assertDatabaseMissing('migration_runs', ['run_key' => 'team-batch-rollback']);
        $result = app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'team-batch-rollback');
        $this->assertSame('VND', $result['currency']);
        $this->assertSame(2, DB::table('team_settlement_currency_bases')->where('settlement_id', $debt->id)->count());
    }

    public function test_basis_uses_rebuilt_split_and_adjustment_total_when_rounding_diverges(): void
    {
        [$owner, $team, $account, $transactions, $splits] = $this->fixture();
        $batch = TeamSettlementBatch::create(['finance_scope_id' => $team->id, 'period_start' => '2026-07-01',
            'period_end' => '2026-07-31', 'currency' => 'USD', 'status' => 'closed',
            'closed_by_user_id' => $owner->id, 'closed_at' => now()]);
        $debt = \App\Models\TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $team->id,
            'member_user_id' => $owner->id, 'amount_due' => '0.01', 'amount_paid' => '0', 'status' => 'open']);
        $splits[0]->update(['status' => 'included', 'team_member_settlement_id' => $debt->id]);
        DB::table('settlement_adjustments')->insert(['team_member_settlement_id' => $debt->id,
            'approved_by_user_id' => $owner->id, 'amount' => '0.01', 'reason' => 'Fixture',
            'idempotency_key' => (string) \Illuminate\Support\Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        $this->app->instance(CurrencyChangeEngine::class, new TeamSplitCurrencyChangeEngine());
        $preview = app(CurrencyChangePreviewRegistry::class)->create($team, $owner, 'VND', '50');
        app(CurrencyChangePublisher::class)->confirm($preview['preview_id'], $owner, 'team-rounding-divergence');
        $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $debt->id)->orderByDesc('version')->first();
        $this->assertSame('0.020000000000000000', $basis->source_remaining);
        $this->assertEquals(2, $basis->team_remaining); // 1 from split + 1 from adjustment.
        $this->assertSame('1.000', $debt->fresh()->amount_due);
        $this->assertEquals(1, DB::table('settlement_adjustments')->where('team_member_settlement_id', $debt->id)->value('amount'));
        $this->assertSame('1.000', app(\App\Services\Finance\CurrencyConversionMath::class)->convert('0.02', '50', 'VND'));
    }

    private function fixture(): array
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $teams = app(TeamScopeService::class);
        $team = $teams->createTeam($owner, ['name' => 'Split conversion', 'currency' => 'USD']);
        $members = [$owner, User::factory()->create(['status' => 'active']), User::factory()->create(['status' => 'active'])];
        $category = Category::create(['finance_scope_id' => $team->id, 'created_by_user_id' => $owner->id,
            'name' => 'Split expense', 'type' => 'expense']);
        RoleCategoryPermission::create(['role_id' => $teams->roleForKey($team, 'team-owner')->id, 'category_id' => $category->id]);
        $leaf = SubCategory::create(['finance_scope_id' => $team->id, 'created_by_user_id' => $owner->id,
            'category_id' => $category->id, 'name' => 'Split leaf']);
        $account = Account::create(['finance_scope_id' => $team->id, 'created_by_user_id' => $owner->id,
            'name' => 'USD wallet', 'currency' => 'USD', 'opening_balance' => '1']);
        $transactions = [];
        foreach (['0.03', '0.01'] as $amount) {
            $transactions[] = Transaction::recordForCurrency('USD', ['finance_scope_id' => $team->id,
                'created_by_user_id' => $owner->id, 'account_id' => $account->id, 'sub_category_id' => $leaf->id,
                'name' => 'Team split', 'type' => 'expense', 'status' => 'settled', 'amount' => $amount,
                'transaction_date' => '2026-07-10']);
        }
        $splits = [];
        foreach (['pending', 'pending', 'waived', 'voided'] as $index => $status) {
            $splits[] = TeamTransactionSplit::create(['transaction_id' => $transactions[$index === 3 ? 1 : 0]->id,
                'finance_scope_id' => $team->id, 'member_user_id' => $members[$index === 3 ? 0 : $index]->id,
                'created_by_user_id' => $owner->id, 'amount' => '0.01', 'status' => $status]);
        }

        return [$owner, $team, $account, $transactions, $splits];
    }
}
