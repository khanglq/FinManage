<?php

namespace Tests\Feature\Teams;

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
use App\Services\Teams\TeamScopeService;
use App\Services\Teams\TeamSettlementPaymentService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TeamSettlementReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_report_shows_verified_settlement_debt_and_confirmed_payments(): void
    {
        $fixture = $this->reportFixture();
        $transactionId = $fixture['settlement']->splits()->firstOrFail()->transaction_id;
        DB::table('transactions')->where('id', $transactionId)->update(['currency_snapshot' => 'VND']);

        $assertDebt = function (string $paid, string $remaining) use ($fixture): void {
            $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
                ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('debt_summary.currency', 'VND')
                ->where('debt_summary.due', '100.000')
                ->where('debt_summary.paid', $paid)
                ->where('debt_summary.remaining', $remaining));
        };

        $assertDebt('0.000', '100.000');
        $payment = app(TeamSettlementPaymentService::class)->submitPayment(
            $fixture['settlement'], '40.000', $fixture['member'], $fixture['paymentInput'],
        );
        $assertDebt('0.000', '100.000');
        app(TeamSettlementPaymentService::class)->confirmPayment($payment, $fixture['owner']);
        $assertDebt('40.000', '60.000');
        DB::table('transactions')->where('id', $payment->personal_transaction_id)->update(['currency_snapshot' => 'USD']);
        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('debt_summary', null)->where('debt_summary_unavailable', true));
    }

    public function test_team_report_does_not_sum_debt_with_unverified_currency(): void
    {
        $fixture = $this->reportFixture();
        $transactionId = $fixture['settlement']->splits()->firstOrFail()->transaction_id;
        DB::table('transactions')->where('id', $transactionId)->update(['currency_snapshot' => null]);
        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('debt_summary', null)
            ->where('debt_summary_unavailable', true));
    }

    public function test_team_views_do_not_infer_or_combine_unknown_transaction_currency(): void
    {
        $fixture = $this->reportFixture();
        $transactionId = $fixture['settlement']->splits()->firstOrFail()->transaction_id;
        DB::table('transactions')->where('id', $transactionId)->update(['currency_snapshot' => null]);

        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/transactions")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('unknown_currency_count', 1)->where('summary', null)
            ->missing('summary_by_currency.UNKNOWN'));
        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('unknown_currency_count', 1)->where('balance_by_currency', []));
    }

    public function test_team_debt_report_respects_member_visibility_and_approved_adjustments(): void
    {
        $fixture = $this->reportFixture();
        $other = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($fixture['team'], $other);
        $otherDebt = TeamMemberSettlement::create([
            'batch_id' => $fixture['batch']->id, 'finance_scope_id' => $fixture['team']->id,
            'member_user_id' => $other->id, 'amount_due' => '20', 'amount_paid' => '0', 'status' => 'open',
        ]);
        TeamTransactionSplit::create([
            'transaction_id' => $fixture['settlement']->splits()->firstOrFail()->transaction_id,
            'finance_scope_id' => $fixture['team']->id, 'member_user_id' => $other->id,
            'team_member_settlement_id' => $otherDebt->id, 'amount' => '20',
            'status' => TeamTransactionSplit::STATUS_INCLUDED, 'created_by_user_id' => $fixture['owner']->id,
        ]);
        DB::table('settlement_adjustments')->insert([
            'team_member_settlement_id' => $fixture['settlement']->id, 'approved_by_user_id' => $fixture['owner']->id,
            'amount' => '-10', 'reason' => 'Approved correction', 'idempotency_key' => (string) Str::uuid(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('debt_summary.remaining', '110.000'));
        $this->actingAs($fixture['member'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('debt_summary.remaining', '90.000'));
        app(TeamScopeService::class)->roleForKey($fixture['team'], 'team-member')->revokePermissionTo('teams.settlements.view');
        $this->actingAs($fixture['member'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('debt_summary', null)->where('debt_summary_unavailable', false));
    }

    public function test_team_debt_report_refuses_to_sum_an_inconsistent_split(): void
    {
        $fixture = $this->reportFixture();
        DB::table('team_transaction_splits')->where('team_member_settlement_id', $fixture['settlement']->id)
            ->update(['amount' => '99.000']);
        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('debt_summary', null)->where('debt_summary_unavailable', true));
    }

    public function test_team_debt_report_does_not_expose_another_members_hidden_category(): void
    {
        $fixture = $this->reportFixture();
        $split = $fixture['settlement']->splits()->with('transaction.subCategory')->firstOrFail();
        $ownerRole = app(TeamScopeService::class)->roleForKey($fixture['team'], 'team-owner');
        RoleCategoryPermission::query()->where('role_id', $ownerRole->id)
            ->where('category_id', $split->transaction->subCategory->category_id)->delete();

        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('debt_summary', null)->where('debt_summary_unavailable', false));
        $this->actingAs($fixture['member'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('debt_summary.remaining', '100.000'));
    }

    public function test_settlement_payment_rejects_account_in_a_different_currency(): void
    {
        $fixture = $this->reportFixture();
        DB::table('accounts')
            ->where('id', $fixture['paymentInput']['personal_account_id'])
            ->update(['currency' => 'USD']);
        $before = Transaction::query()->count();

        try {
            app(TeamSettlementPaymentService::class)->submitPayment(
                $fixture['settlement'], '40', $fixture['member'], $fixture['paymentInput'],
            );
            $this->fail('A payment must not exchange currencies implicitly.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('personal_account_id', $exception->errors());
        }

        $this->assertSame($before, Transaction::query()->count());
        $this->assertDatabaseCount('team_settlement_payments', 0);
    }

    public function test_confirm_rejects_old_pending_payment_with_different_currency(): void
    {
        $fixture = $this->reportFixture();
        $payment = app(TeamSettlementPaymentService::class)->submitPayment(
            $fixture['settlement'], '40', $fixture['member'], $fixture['paymentInput'],
        );
        DB::table('transactions')
            ->where('id', $payment->team_payment_transaction_id)->update(['currency_snapshot' => 'USD']);
        try {
            app(TeamSettlementPaymentService::class)->confirmPayment($payment, $fixture['owner']);
            $this->fail('An inconsistent historical payment must not be confirmed.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment', $exception->errors());
        }
        $this->assertSame('pending_confirmation', $payment->fresh()->status);
        $this->assertSame('0.000', $fixture['settlement']->fresh()->amount_paid);
    }

    public function test_team_report_separates_currency_and_ignores_upcoming_transactions(): void
    {
        $fixture = $this->reportFixture();
        $original = Transaction::query()->where('finance_scope_id', $fixture['team']->id)->firstOrFail();
        $usdAccount = Account::create([
            'created_by_user_id' => $fixture['owner']->id,
            'finance_scope_id' => $fixture['team']->id,
            'name' => 'USD wallet', 'currency' => 'USD', 'opening_balance' => '0',
        ]);
        $usd = $original->replicate();
        $usd->account_id = $usdAccount->id;
        $usd->name = 'USD expense';
        $usd->amount = '14.75';
        $usd->save();
        $upcoming = $usd->replicate();
        $upcoming->name = 'Upcoming USD';
        $upcoming->status = 'upcoming';
        $upcoming->amount = '10';
        $upcoming->save();

        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('summary', null)
            ->where('summary_by_currency.VND.expense_total', '100.000')
            ->where('summary_by_currency.USD.expense_total', '14.750')
            ->where('debt_summary', null)
            ->has('category_rows', 2)
            ->has('recent_transactions', 2)
            ->where('recent_transactions.0.currency', 'USD'));
    }

    public function test_team_report_does_not_sum_transactions_of_unknown_currency(): void
    {
        $fixture = $this->reportFixture();
        $transaction = Transaction::query()->where('finance_scope_id', $fixture['team']->id)->firstOrFail();
        $other = $transaction->replicate();
        $other->name = 'Unknown currency expense';
        $other->save();
        DB::table('accounts')->where('id', $transaction->account_id)->update(['currency' => null]);
        DB::table('transactions')->whereIn('id', [$transaction->id, $other->id])->update(['currency_snapshot' => null]);

        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('unknown_currency_count', 2)
            ->where('summary', null)
            ->where('summary_by_currency', [])
            ->has('category_rows', 0)
            ->has('recent_transactions', 2));
    }

    public function test_team_report_counts_real_transactions_without_double_counting_splits(): void
    {
        $fixture = $this->reportFixture();

        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Teams/Reports')
                ->where('summary.income_total', '0.000')
                ->where('summary.expense_total', '100.000')
                ->where('summary.transaction_count', 1)
                ->where('debt_summary.remaining', '100.000')
                ->where('recent_transactions.0.name', 'Team Event'));

        $payment = app(TeamSettlementPaymentService::class)->submitPayment(
            $fixture['settlement'],
            '40.000',
            $fixture['member'],
            $fixture['paymentInput'],
        );

        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.income_total', '0.000')
                ->where('summary.expense_total', '100.000')
                ->where('summary.transaction_count', 1));

        app(TeamSettlementPaymentService::class)->confirmPayment($payment, $fixture['owner']);

        $this->actingAs($fixture['owner'])->get("/teams/{$fixture['team']->code}/reports")
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.income_total', '40.000')
                ->where('summary.expense_total', '100.000')
                ->where('summary.transaction_count', 2)
                ->where('debt_summary.remaining', '60.000'));

        $this->actingAs($fixture['member'])->get('/personal/finance/reports')
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.expense_total', '40.000'));
    }

    public function test_settlement_page_limits_member_rows_and_does_not_expose_personal_finance_dimensions(): void
    {
        $fixture = $this->reportFixture();
        $otherMember = User::factory()->create(['status' => 'active']);
        app(TeamScopeService::class)->addAcceptedMember($fixture['team'], $otherMember);
        $otherSettlement = TeamMemberSettlement::create([
            'batch_id' => $fixture['batch']->id,
            'finance_scope_id' => $fixture['team']->id,
            'member_user_id' => $otherMember->id,
            'amount_due' => '20.000',
            'amount_paid' => '0.000',
            'status' => TeamMemberSettlement::STATUS_OPEN,
        ]);
        TeamTransactionSplit::create([
            'transaction_id' => $fixture['settlement']->splits()->firstOrFail()->transaction_id,
            'finance_scope_id' => $fixture['team']->id,
            'member_user_id' => $otherMember->id,
            'team_member_settlement_id' => $otherSettlement->id,
            'amount' => '20.000',
            'status' => TeamTransactionSplit::STATUS_INCLUDED,
            'created_by_user_id' => $fixture['owner']->id,
        ]);
        $payment = app(TeamSettlementPaymentService::class)->submitPayment(
            $fixture['settlement'],
            '40.000',
            $fixture['member'],
            $fixture['paymentInput'],
        );

        DB::table('transactions')
            ->where('id', $payment->team_payment_transaction_id)
            ->update(['currency_snapshot' => 'USD']);

        $response = $this->actingAs($fixture['owner'])
            ->get("/teams/{$fixture['team']->code}/settlements")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Teams/Settlements/Index')
                ->has('settlements', 2)
                ->where('settlements.0.currency', 'VND')
                ->where('settlements.0.effective_due', '100.000')
                ->where('settlements.0.available_amount', '60.000')
                ->where('settlements.1.currency', 'VND')
                ->missing('settlements.0.splits')
                ->has('settlements.0.payments.0')
                ->where('settlements.0.payments.0.currency', 'USD')
                ->missing('settlements.0.payments.0.personal_account_id')
                ->missing('settlements.0.payments.0.personal_sub_category_id')
                ->missing('settlements.0.payments.0.personal_transaction'));
        $this->assertNotNull($response);

        $this->actingAs($fixture['member'])
            ->get("/teams/{$fixture['team']->code}/settlements")
            ->assertInertia(fn (Assert $page) => $page
                ->has('settlements', 1)
                ->where('settlements.0.member_user_id', $fixture['member']->id)
                ->where('settlements.0.payments.0.id', $payment->id));
    }

    /**
     * @return array<string, mixed>
     */
    private function reportFixture(): array
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $teamService = app(TeamScopeService::class);
        $team = $teamService->createTeam($owner, ['name' => 'Report Team']);
        $teamService->addAcceptedMember($team, $member);
        $personalScope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);

        $teamAccount = Account::create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'name' => 'Team Wallet',
            'currency' => 'VND',
            'opening_balance' => '0.000',
        ]);
        $teamExpenseCategory = Category::create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'name' => 'Team Expense',
            'type' => 'expense',
        ]);
        $teamExpenseSubCategory = SubCategory::create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'category_id' => $teamExpenseCategory->id,
            'name' => 'Event',
        ]);
        RoleCategoryPermission::firstOrCreate([
            'role_id' => $teamService->roleForKey($team, 'team-member')->id,
            'category_id' => $teamExpenseCategory->id,
        ]);
        RoleCategoryPermission::firstOrCreate([
            'role_id' => $teamService->roleForKey($team, 'team-owner')->id,
            'category_id' => $teamExpenseCategory->id,
        ]);
        $teamIncomeCategory = Category::create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'name' => 'Team Income',
            'type' => 'income',
        ]);
        $teamIncomeSubCategory = SubCategory::create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'category_id' => $teamIncomeCategory->id,
            'name' => 'Settlement',
        ]);
        RoleCategoryPermission::firstOrCreate([
            'role_id' => $teamService->roleForKey($team, 'team-member')->id,
            'category_id' => $teamIncomeCategory->id,
        ]);
        RoleCategoryPermission::firstOrCreate([
            'role_id' => $teamService->roleForKey($team, 'team-owner')->id,
            'category_id' => $teamIncomeCategory->id,
        ]);
        $personalAccount = Account::create([
            'created_by_user_id' => $member->id,
            'finance_scope_id' => $personalScope->id,
            'name' => 'Personal Wallet',
            'currency' => 'VND',
            'opening_balance' => '0.000',
        ]);
        $personalCategory = Category::create([
            'created_by_user_id' => $member->id,
            'finance_scope_id' => $personalScope->id,
            'name' => 'Team Activity',
            'type' => 'expense',
        ]);
        $personalSubCategory = SubCategory::create([
            'created_by_user_id' => $member->id,
            'finance_scope_id' => $personalScope->id,
            'category_id' => $personalCategory->id,
            'name' => 'Team Payment',
        ]);
        $expense = Transaction::create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'account_id' => $teamAccount->id,
            'sub_category_id' => $teamExpenseSubCategory->id,
            'global_sub_category_id' => $teamExpenseSubCategory->id,
            'type' => 'expense',
            'status' => 'settled',
            'name' => 'Team Event',
            'amount' => '100.000',
            'transaction_date' => '2026-07-10',
        ]);
        $split = TeamTransactionSplit::create([
            'transaction_id' => $expense->id,
            'finance_scope_id' => $team->id,
            'member_user_id' => $member->id,
            'amount' => '100.000',
            'status' => TeamTransactionSplit::STATUS_PENDING,
            'created_by_user_id' => $owner->id,
        ]);
        $batch = TeamSettlementBatch::create([
            'finance_scope_id' => $team->id,
            'period_start' => '2026-07-01',
            'period_end' => '2026-07-31',
            'currency' => 'VND',
            'status' => TeamSettlementBatch::STATUS_CLOSED,
            'closed_by_user_id' => $owner->id,
            'closed_at' => now(),
        ]);
        $settlement = TeamMemberSettlement::create([
            'batch_id' => $batch->id,
            'finance_scope_id' => $team->id,
            'member_user_id' => $member->id,
            'amount_due' => '100.000',
            'amount_paid' => '0.000',
            'status' => TeamMemberSettlement::STATUS_OPEN,
        ]);
        $split->update([
            'status' => TeamTransactionSplit::STATUS_INCLUDED,
            'team_member_settlement_id' => $settlement->id,
        ]);

        return [
            'owner' => $owner,
            'member' => $member,
            'team' => $team,
            'batch' => $batch,
            'settlement' => $settlement,
            'paymentInput' => [
                'idempotency_key' => (string) Str::uuid(),
                'team_account_id' => $teamAccount->id,
                'team_sub_category_id' => $teamIncomeSubCategory->id,
                'personal_account_id' => $personalAccount->id,
                'personal_sub_category_id' => $personalSubCategory->id,
                'paid_at' => '2026-08-01',
            ],
        ];
    }
}
