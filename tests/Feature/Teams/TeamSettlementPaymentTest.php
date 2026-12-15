<?php

namespace Tests\Feature\Teams;

use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\TeamFinanceSetting;
use App\Models\TeamMemberSettlement;
use App\Models\TeamSettlementBatch;
use App\Models\TeamSettlementPayment;
use App\Models\TeamTransactionSplit;
use App\Models\Transaction;
use App\Models\User;
use App\Modules\TeamFunds\Application\AdjustClosedObligation;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Teams\TeamScopeService;
use App\Services\Teams\TeamSettlementPaymentService;
use Brick\Math\BigDecimal;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class TeamSettlementPaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_generated_settlement_payment_names_follow_the_request_language(): void
    {
        foreach (['vi', 'en'] as $locale) {
            app()->setLocale($locale);
            $fixture = $this->paymentFixture();
            $payment = app(TeamSettlementPaymentService::class)->submitPayment($fixture['settlement'], '40', $fixture['member'], $this->paymentInput($fixture));
            $this->assertSame($locale === 'vi' ? $fixture['member']->name.' thanh toán khoản quyết toán' : $fixture['member']->name.' settlement payment', $payment->teamTransaction->name);
            $this->assertSame($locale === 'vi' ? 'Thanh toán '.$fixture['team']->name : 'Payment to '.$fixture['team']->name, $payment->personalTransaction->name);
            $this->assertSame($fixture['teamIncomeSubCategory']->id, $payment->teamTransaction->sub_category_id);
            $this->assertSame($fixture['personalExpenseSubCategory']->id, $payment->personalTransaction->sub_category_id);
            foreach ([$payment->teamTransaction, $payment->personalTransaction] as $leg) {
                $this->assertNull($leg->global_sub_category_id);
                $this->assertNull($leg->project_sub_category_id);
            }
        }
    }

    public function test_personal_payment_without_reviewer_returns_form_error(): void
    {
        $f = $this->paymentFixture();
        TeamFinanceSetting::create(['finance_scope_id' => $f['team']->id, 'default_contribution_account_id' => $f['teamAccount']->id,
            'default_contribution_sub_category_id' => $f['teamIncomeSubCategory']->id, 'updated_by_user_id' => $f['owner']->id]);
        $f['owner']->update(['status' => 'inactive']);
        $this->actingAs($f['member'])->from('/personal/finance/team-payments')->post('/personal/finance/team-payments/'.$f['settlement']->id.'/payments', [
            'idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $f['personalAccount']->id,
            'personal_sub_category_id' => $f['personalExpenseSubCategory']->id, 'amount' => '40', 'paid_at' => '2026-08-02',
        ])->assertRedirect('/personal/finance/team-payments')->assertSessionHasErrors(['team']);
        $this->assertSame(0, $f['settlement']->payments()->count());
    }

    public function test_actual_refund_is_a_separate_personal_income_without_changing_the_payment(): void
    {
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $service->rejectPayment($payment, $f['owner'], 'Đã hoàn tiền');
        $category = Category::create(['created_by_user_id' => $f['member']->id, 'finance_scope_id' => $f['personalScope']->id,
            'name' => 'Hoàn tiền', 'type' => 'income']);
        $leaf = SubCategory::create(['created_by_user_id' => $f['member']->id, 'finance_scope_id' => $f['personalScope']->id,
            'category_id' => $category->id, 'name' => 'Hoàn từ Team']);
        $reference = 'TEAM-REFUND-'.$payment->id;
        $this->actingAs($f['member'])->post('/personal/finance/transactions', ['account_id' => $f['personalAccount']->id,
            'sub_category_id' => $leaf->id, 'type' => 'income', 'name' => 'Nhận tiền hoàn từ Team', 'amount' => '40',
            'transaction_date' => '2026-08-03', 'reference' => $reference])->assertRedirect()->assertSessionHasNoErrors();
        $refund = Transaction::query()->where('finance_scope_id', $f['personalScope']->id)->where('reference', $reference)->sole();
        $this->assertSame('income', $refund->type);
        $this->assertSame('settled', $refund->status);
        $this->assertFalse($refund->financeOperationLink()->exists());
        $this->assertSame('settled', $payment->fresh()->personalTransaction->status);
        $this->assertSame('rejected', $payment->fresh()->teamTransaction->status);
        $this->assertSame('0.000', $f['settlement']->fresh()->amount_paid);
    }

    public function test_payment_requires_an_independent_active_reviewer_with_category_access(): void
    {
        $f = $this->paymentFixture();
        $f['owner']->update(['status' => 'inactive']);
        $input = $this->paymentInput($f);
        $service = app(TeamSettlementPaymentService::class);
        try {
            $service->submitPayment($f['settlement'], '40', $f['member'], $input);
            $this->fail('A payment must have an independent active reviewer.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('team', $error->errors());
        }
        $this->assertSame(0, $f['settlement']->payments()->count());
        $this->assertFalse(DB::table('finance_intent_claims')->where('public_key', $input['idempotency_key'])->exists());
        $reviewer = User::factory()->create(['status' => 'active']);
        $teams = app(TeamScopeService::class);
        $teams->addAcceptedMember($f['team'], $reviewer, 'team-treasurer');
        try {
            $service->submitPayment($f['settlement'], '40', $f['member'], $input);
            $this->fail('A reviewer must have access to the receiving category.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('team', $error->errors());
        }
        RoleCategoryPermission::firstOrCreate(['role_id' => $teams->roleForKey($f['team'], 'team-treasurer')->id,
            'category_id' => $f['teamIncomeSubCategory']->category_id]);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $input);
        $this->assertSame('pending_confirmation', $payment->status);
    }

    public function test_reviewer_can_confirm_existing_payment_after_debtor_leaves_team(): void
    {
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        FinanceScopeMember::query()->where('finance_scope_id', $f['team']->id)
            ->where('user_id', $f['member']->id)->update(['status' => 'left']);
        $confirmed = $service->confirmPayment($payment, $f['owner']);
        $this->assertSame('confirmed', $confirmed->status);
        $this->assertSame('40.000', $f['settlement']->fresh()->amount_paid);
        $this->assertSame('settled', $confirmed->personalTransaction->status);
    }

    public function test_review_blocks_inconsistent_payment_leg_status(): void
    {
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        DB::table('transactions')->where('id', $payment->team_payment_transaction_id)->update(['status' => 'settled']);
        foreach (['confirm', 'reject'] as $decision) {
            try {
                $decision === 'confirm' ? $service->confirmPayment($payment, $f['owner']) : $service->rejectPayment($payment, $f['owner'], 'Sai trạng thái');
                $this->fail('Inconsistent payment legs must not be reviewed.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('payment', $error->errors());
            }
            $this->assertSame('pending_confirmation', $payment->fresh()->status);
        }
    }

    public function test_submitter_cannot_review_own_payment_even_with_permission(): void
    {
        $f = $this->paymentFixture();
        $role = app(TeamScopeService::class)->roleForKey($f['team'], 'team-member');
        $role->givePermissionTo('teams.settlements.confirm');
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        foreach (['confirm', 'reject'] as $decision) {
            try {
                $decision === 'confirm' ? $service->confirmPayment($payment, $f['member']) : $service->rejectPayment($payment, $f['member'], 'Lý do');
                $this->fail('The submitter must not review their own payment.');
            } catch (HttpException $error) {
                $this->assertSame(403, $error->getStatusCode());
            }
        }
        $this->assertSame('pending_confirmation', $payment->fresh()->status);
    }

    public function test_review_replay_rechecks_active_reviewer(): void
    {
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $service->confirmPayment($payment, $f['owner']);
        $f['owner']->update(['status' => 'inactive']);
        try {
            $service->confirmPayment($payment, $f['owner']);
            $this->fail('An inactive reviewer must not replay the decision.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        $this->assertSame('40.000', $f['settlement']->fresh()->amount_paid);
    }

    public function test_adjustment_requires_manager_and_rejects_blank_reason(): void
    {
        $f = $this->paymentFixture();
        $service = app(AdjustClosedObligation::class);
        try {
            $service->handle($f['member'], $f['settlement'], '-10', 'Không có quyền', (string) Str::uuid());
            $this->fail('Member must not adjust a closed obligation.');
        } catch (HttpException $error) {
            $this->assertSame(403, $error->getStatusCode());
        }
        try {
            $service->handle($f['owner'], $f['settlement'], '-10', '  ', (string) Str::uuid());
            $this->fail('Adjustment requires a reason.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('reason', $error->errors());
            $this->assertSame(__('lang.team_settlement_adjustment_reason_invalid'), $error->errors()['reason'][0]);
        }
        try {
            $service->handle($f['owner'], $f['settlement'], '-10', 'Miễn một phần', 'invalid-key');
            $this->fail('Adjustment requires a valid key.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('idempotency_key', $error->errors());
        }
        try {
            $service->handle($f['owner'], $f['settlement'], '-0.001', 'Sai độ chính xác VND', (string) Str::uuid());
            $this->fail('VND adjustments must use whole units.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('amount', $error->errors());
        }
        $this->assertSame(0, DB::table('settlement_adjustments')->where('team_member_settlement_id', $f['settlement']->id)->count());
    }

    public function test_confirm_keeps_pending_status_when_another_payment_waits(): void
    {
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $first = $service->submitPayment($f['settlement'], '20', $f['member'], $this->paymentInput($f));
        $service->submitPayment($f['settlement']->fresh(), '30', $f['member'], $this->paymentInput($f));
        $service->confirmPayment($first, $f['owner']);
        $this->assertSame('20.000', $f['settlement']->fresh()->amount_paid);
        $this->assertSame(TeamMemberSettlement::STATUS_PENDING_CONFIRMATION, $f['settlement']->fresh()->status);
    }

    public function test_adjustment_is_idempotent_keeps_cash_and_respects_pending_reservations(): void
    {
        $f = $this->paymentFixture();
        $f['settlement']->update(['amount_paid' => '30.000']);
        app(TeamSettlementPaymentService::class)->submitPayment($f['settlement'], '20', $f['member'], $this->paymentInput($f));
        $transactionsBefore = Transaction::query()->count();
        $service = app(AdjustClosedObligation::class);
        $key = (string) Str::uuid();
        $first = $service->handle($f['owner'], $f['settlement'], '-10.000', 'Miễn một phần', $key);
        $again = $service->handle($f['owner'], $f['settlement'], '-10', 'Miễn một phần', $key);
        $this->assertSame($first->id, $again->id);
        $this->assertSame('100.000', $f['settlement']->fresh()->amount_due);
        $this->assertSame('30.000', $f['settlement']->fresh()->amount_paid);
        $this->assertSame($transactionsBefore, Transaction::query()->count());
        $this->assertSame(1, DB::table('settlement_adjustments')->where('team_member_settlement_id', $f['settlement']->id)->count());
        try {
            $service->handle($f['owner'], $f['settlement'], '-11', 'Miễn một phần', $key);
            $this->fail('Changed content must conflict.');
        } catch (ConflictHttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        try {
            $service->handle($f['owner'], $f['settlement'], '-41', 'Vượt số còn lại', (string) Str::uuid());
            $this->fail('Adjustment must preserve paid and reserved amounts.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('amount', $error->errors());
        }
        $this->assertSame(1, DB::table('settlement_adjustments')->where('team_member_settlement_id', $f['settlement']->id)->count());
        $this->assertSame($transactionsBefore, Transaction::query()->count());
        $this->actingAs($f['member'])->get('/personal/finance/team-payments')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('obligations.0.amount_due', '100.000')
            ->where('obligations.0.amount_adjustment', '-10.000')
            ->where('obligations.0.amount_paid', '30.000')
            ->where('obligations.0.amount_pending', '20.000')
            ->where('obligations.0.amount_available', '40.000'));
    }

    public function test_review_requires_reason_and_replays_rejection_only_for_same_reason(): void
    {
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        try {
            $service->rejectPayment($payment, $f['owner'], '  ');
            $this->fail('Rejection requires a reason.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('reason', $error->errors());
        }
        $first = $service->rejectPayment($payment, $f['owner'], ' Chưa nhận được tiền ');
        $again = $service->rejectPayment($payment, $f['owner'], 'Chưa nhận được tiền');
        $this->assertSame($first->id, $again->id);
        $this->assertSame('Chưa nhận được tiền', $again->rejection_reason);
        $this->assertSame('settled', $again->personalTransaction->status);
        $this->assertSame('rejected', $again->teamTransaction->status);
        $this->assertSame('0.000', $f['settlement']->fresh()->amount_paid);
        foreach (['confirm', 'different_reason'] as $decision) {
            try {
                $decision === 'confirm' ? $service->confirmPayment($payment, $f['owner']) : $service->rejectPayment($payment, $f['owner'], 'Lý do khác');
                $this->fail('A different review intent must conflict.');
            } catch (ConflictHttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
        }
    }

    public function test_confirm_replay_is_idempotent_and_opposite_decision_conflicts(): void
    {
        $f = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($f['settlement'], '40', $f['member'], $this->paymentInput($f));
        $service->confirmPayment($payment, $f['owner']);
        $this->assertSame($payment->id, $service->confirmPayment($payment, $f['owner'])->id);
        $this->assertSame('40.000', $f['settlement']->fresh()->amount_paid);
        foreach (['vi' => 'Khoản thanh toán đã được xử lý.', 'en' => 'This payment has already been processed.'] as $locale => $message) {
            app()->setLocale($locale);
            try {
                $service->rejectPayment($payment, $f['owner'], 'Không đồng ý');
                $this->fail('Opposite decision must conflict.');
            } catch (ConflictHttpException $error) {
                $this->assertSame(409, $error->getStatusCode());
                $this->assertSame($message, $error->getMessage());
            }
        }
    }

    public function test_settlement_paid_amount_conversion_preserves_large_decimal_value(): void
    {
        $service = app(TeamSettlementPaymentService::class);
        $method = new \ReflectionMethod($service, 'minorUnitsAllowZero');

        $this->assertSame(123456789012345670, $method->invoke($service, '123456789012345.670'));
    }

    public function test_settlement_rejects_amount_that_overflows_minor_units(): void
    {
        $service = app(TeamSettlementPaymentService::class);
        $method = new \ReflectionMethod($service, 'minorUnits');
        $this->expectException(ValidationException::class);
        $method->invoke($service, '9223372036854775.808', 'amount');
    }

    public function test_member_submit_creates_team_and_personal_transactions_without_marking_debt_paid(): void
    {
        $fixture = $this->paymentFixture();

        $payment = app(TeamSettlementPaymentService::class)->submitPayment(
            $fixture['settlement'],
            '40.000',
            $fixture['member'],
            $this->paymentInput($fixture),
        );

        $this->assertSame(TeamSettlementPayment::STATUS_PENDING_CONFIRMATION, $payment->status);
        $this->assertSame($fixture['member']->id, $payment->initiated_by_user_id);
        $this->assertSame('40.000', $payment->amount);

        $teamTransaction = $payment->teamTransaction;
        $personalTransaction = $payment->personalTransaction;

        $this->assertSame($fixture['team']->id, $teamTransaction->finance_scope_id);
        $this->assertSame('income', $teamTransaction->type);
        $this->assertSame('pending_confirmation', $teamTransaction->status);
        $this->assertSame('VND', $teamTransaction->currency_snapshot);
        $this->assertSame($fixture['teamAccount']->id, $teamTransaction->account_id);
        $this->assertSame($fixture['teamIncomeSubCategory']->id, $teamTransaction->sub_category_id);

        $this->assertSame($fixture['personalScope']->id, $personalTransaction->finance_scope_id);
        $this->assertSame('expense', $personalTransaction->type);
        $this->assertSame('settled', $personalTransaction->status);
        $this->assertSame('VND', $personalTransaction->currency_snapshot);
        $this->assertSame($fixture['personalAccount']->id, $personalTransaction->account_id);
        $this->assertSame($fixture['personalExpenseSubCategory']->id, $personalTransaction->sub_category_id);

        $settlement = $fixture['settlement']->fresh();
        $this->assertSame('0.000', $settlement->amount_paid);
        $this->assertSame(TeamMemberSettlement::STATUS_PENDING_CONFIRMATION, $settlement->status);
    }

    public function test_payment_replay_returns_one_operation_and_two_immutable_legs(): void
    {
        $fixture = $this->paymentFixture();
        $input = [...$this->paymentInput($fixture), 'idempotency_key' => (string) Str::uuid()];
        $service = app(TeamSettlementPaymentService::class);
        $first = $service->submitPayment($fixture['settlement'], '40', $fixture['member'], $input);
        $again = $service->submitPayment($fixture['settlement']->fresh(), '40', $fixture['member'], $input);
        $this->assertSame($first->id, $again->id);
        $this->assertNotNull($first->finance_operation_id);
        $this->assertSame('team_settlement_payment', $first->operation->type->value);
        $this->assertSame(['personal_outflow', 'team_inflow'], $first->operation->transactionLinks()->orderBy('role')
            ->get()->map(fn ($link): string => $link->role->value)->all());
        $this->assertSame(1, $fixture['settlement']->payments()->count());
        $this->assertSame('0.000', $fixture['settlement']->fresh()->amount_paid);
    }

    public function test_former_member_can_submit_own_debt_from_personal_using_team_defaults(): void
    {
        $fixture = $this->paymentFixture();
        TeamFinanceSetting::create(['finance_scope_id' => $fixture['team']->id,
            'default_contribution_account_id' => $fixture['teamAccount']->id,
            'default_contribution_sub_category_id' => $fixture['teamIncomeSubCategory']->id,
            'updated_by_user_id' => $fixture['owner']->id]);
        FinanceScopeMember::query()->where('finance_scope_id', $fixture['team']->id)
            ->where('user_id', $fixture['member']->id)->update(['status' => 'left']);
        $input = ['idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $fixture['personalAccount']->id,
            'personal_sub_category_id' => $fixture['personalExpenseSubCategory']->id, 'paid_at' => '2026-08-02'];
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($fixture['settlement'], '40', $fixture['member'], $input, 'personal');
        $again = $service->submitPayment($fixture['settlement']->fresh(), '40', $fixture['member'], $input, 'personal');
        $this->assertSame($payment->id, $again->id);
        $this->assertSame($fixture['teamAccount']->id, $payment->teamTransaction->account_id);
        $this->assertSame($fixture['teamIncomeSubCategory']->id, $payment->teamTransaction->sub_category_id);
        $this->assertSame('settled', $payment->personalTransaction->status);
        $this->assertSame(1, $fixture['settlement']->payments()->count());
    }

    public function test_former_member_can_pay_through_personal_http_but_not_pay_someone_elses_debt(): void
    {
        $fixture = $this->paymentFixture();
        TeamFinanceSetting::create(['finance_scope_id' => $fixture['team']->id,
            'default_contribution_account_id' => $fixture['teamAccount']->id,
            'default_contribution_sub_category_id' => $fixture['teamIncomeSubCategory']->id,
            'updated_by_user_id' => $fixture['owner']->id]);
        FinanceScopeMember::query()->where('finance_scope_id', $fixture['team']->id)
            ->where('user_id', $fixture['member']->id)->update(['status' => 'left']);
        $url = '/personal/finance/team-payments/'.$fixture['settlement']->id.'/payments';
        $input = ['idempotency_key' => (string) Str::uuid(), 'personal_account_id' => $fixture['personalAccount']->id,
            'personal_sub_category_id' => $fixture['personalExpenseSubCategory']->id, 'amount' => '40', 'paid_at' => '2026-08-02'];
        $this->actingAs($fixture['owner'])->postJson($url, $input)->assertNotFound();
        $this->actingAs($fixture['member'])->post($url, $input)->assertRedirect()->assertSessionHasNoErrors();
        $payment = $fixture['settlement']->payments()->sole();
        $this->post($url, $input)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($payment->id, $fixture['settlement']->payments()->sole()->id);
        $this->assertSame('pending_confirmation', $payment->status);
        $this->assertSame('settled', $payment->personalTransaction->status);
    }

    public function test_payment_rejects_a_debt_currency_that_differs_from_source(): void
    {
        $fixture = $this->paymentFixture();
        $fixture['batch']->update(['currency' => 'USD']);
        try {
            app(TeamSettlementPaymentService::class)->submitPayment($fixture['settlement'], '40', $fixture['member'], $this->paymentInput($fixture));
            $this->fail('A debt with a different currency must not accept a payment.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('amount', $error->errors());
        }
        $this->assertSame(0, $fixture['settlement']->payments()->count());
    }

    public function test_team_replay_rechecks_membership_before_returning_existing_payment(): void
    {
        $fixture = $this->paymentFixture();
        $input = $this->paymentInput($fixture);
        $service = app(TeamSettlementPaymentService::class);
        $service->submitPayment($fixture['settlement'], '40', $fixture['member'], $input);
        FinanceScopeMember::query()->where('finance_scope_id', $fixture['team']->id)
            ->where('user_id', $fixture['member']->id)->update(['status' => 'left']);
        try {
            $service->submitPayment($fixture['settlement']->fresh(), '40', $fixture['member'], $input);
            $this->fail('A former member cannot replay through the Team entry point.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('member', $error->errors());
        }
        $this->assertSame(1, $fixture['settlement']->payments()->count());
    }

    public function test_due_paid_and_pending_limit_the_next_payment_without_creating_an_invalid_intent(): void
    {
        $fixture = $this->paymentFixture();
        $split = $fixture['settlement']->splits()->sole();
        $split->transaction()->update(['amount' => '100000']);
        $split->update(['amount' => '100000']);
        $fixture['settlement']->update(['amount_due' => '100000', 'amount_paid' => '30000', 'status' => 'partial']);
        $service = app(TeamSettlementPaymentService::class);
        $service->submitPayment($fixture['settlement'], '20000', $fixture['member'], $this->paymentInput($fixture));
        $invalid = $this->paymentInput($fixture);
        try {
            $service->submitPayment($fixture['settlement']->fresh(), '50001', $fixture['member'], $invalid);
            $this->fail('A payment greater than the remaining available amount must fail.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('amount', $error->errors());
        }
        $this->assertSame(1, $fixture['settlement']->payments()->count());
        $this->assertDatabaseMissing('finance_intent_claims', ['initiated_by_user_id' => $fixture['member']->id, 'public_key' => $invalid['idempotency_key']]);
        $service->submitPayment($fixture['settlement']->fresh(), '50000', $fixture['member'], $this->paymentInput($fixture));
        $this->assertSame('30000.000', $fixture['settlement']->fresh()->amount_paid);
        $this->assertSame('70000.000', (string) BigDecimal::of($fixture['settlement']->payments()->sum('amount'))->toScale(3));
        $this->assertSame(2, $fixture['settlement']->payments()->count());
    }

    public function test_team_owner_confirms_partial_then_remaining_payment_and_batch_becomes_settled(): void
    {
        $fixture = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);

        $partial = $service->submitPayment(
            $fixture['settlement'],
            '40.000',
            $fixture['member'],
            $this->paymentInput($fixture),
        );
        $service->confirmPayment($partial, $fixture['owner']);

        $this->assertSame(TeamSettlementPayment::STATUS_CONFIRMED, $partial->fresh()->status);
        $this->assertSame('confirmed', $partial->operation->fresh()->status->value);
        $this->assertSame('settled', $partial->teamTransaction->fresh()->status);
        $this->assertSame('40.000', $fixture['settlement']->fresh()->amount_paid);
        $this->assertSame(TeamMemberSettlement::STATUS_PARTIAL, $fixture['settlement']->fresh()->status);
        $this->assertSame(TeamSettlementBatch::STATUS_SETTLING, $fixture['batch']->fresh()->status);

        $remaining = $service->submitPayment(
            $fixture['settlement']->fresh(),
            '60.000',
            $fixture['member'],
            $this->paymentInput($fixture),
        );
        $service->confirmPayment($remaining, $fixture['owner']);

        $this->assertSame('100.000', $fixture['settlement']->fresh()->amount_paid);
        $this->assertSame(TeamMemberSettlement::STATUS_PAID, $fixture['settlement']->fresh()->status);
        $this->assertSame(TeamSettlementBatch::STATUS_SETTLED, $fixture['batch']->fresh()->status);
    }

    public function test_only_the_settlement_member_can_submit_and_overpayment_including_pending_is_rejected(): void
    {
        $fixture = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);

        try {
            $service->submitPayment(
                $fixture['settlement'],
                '10.000',
                $fixture['owner'],
                $this->paymentInput($fixture),
            );
            $this->fail('Team owner must not submit a payment on behalf of the member.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('team_settlement_payments', 0);
        }

        $service->submitPayment(
            $fixture['settlement'],
            '70.000',
            $fixture['member'],
            $this->paymentInput($fixture),
        );

        $this->expectException(ValidationException::class);

        $service->submitPayment(
            $fixture['settlement']->fresh(),
            '31.000',
            $fixture['member'],
            $this->paymentInput($fixture),
        );
    }

    public function test_invalid_personal_dimension_rolls_back_both_transaction_sides(): void
    {
        $fixture = $this->paymentFixture();
        $otherUser = User::factory()->create();
        $otherScope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($otherUser);
        $foreignAccount = Account::create([
            'created_by_user_id' => $otherUser->id,
            'finance_scope_id' => $otherScope->id,
            'name' => 'Foreign Wallet',
            'opening_balance' => '0.000',
        ]);
        $transactionCount = Transaction::query()->count();

        $this->expectException(ValidationException::class);

        try {
            app(TeamSettlementPaymentService::class)->submitPayment(
                $fixture['settlement'],
                '40.000',
                $fixture['member'],
                [
                    ...$this->paymentInput($fixture),
                    'personal_account_id' => $foreignAccount->id,
                ],
            );
        } finally {
            $this->assertSame($transactionCount, Transaction::query()->count());
            $this->assertDatabaseCount('team_settlement_payments', 0);
            $this->assertSame('0.000', $fixture['settlement']->fresh()->amount_paid);
        }
    }

    public function test_rejected_payment_keeps_personal_expense_and_rejects_team_leg_and_operation(): void
    {
        $fixture = $this->paymentFixture();
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment(
            $fixture['settlement'],
            '40.000',
            $fixture['member'],
            $this->paymentInput($fixture),
        );

        $service->rejectPayment($payment, $fixture['owner'], 'Chưa nhận được tiền.');

        $this->assertSame(TeamSettlementPayment::STATUS_REJECTED, $payment->fresh()->status);
        $this->assertSame('rejected', $payment->teamTransaction->fresh()->status);
        $this->assertSame('settled', $payment->personalTransaction->fresh()->status);
        $this->assertSame('rejected', $payment->operation->fresh()->status->value);
        $this->assertSame('0.000', $fixture['settlement']->fresh()->amount_paid);
        $this->assertSame(TeamMemberSettlement::STATUS_OPEN, $fixture['settlement']->fresh()->status);
    }

    public function test_confirm_uses_approved_adjustments_when_marking_debt_paid(): void
    {
        $fixture = $this->paymentFixture();
        DB::table('settlement_adjustments')->insert(['team_member_settlement_id' => $fixture['settlement']->id,
            'approved_by_user_id' => $fixture['owner']->id, 'amount' => '-10', 'reason' => 'Approved',
            'idempotency_key' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        $service = app(TeamSettlementPaymentService::class);
        $payment = $service->submitPayment($fixture['settlement'], '90', $fixture['member'], $this->paymentInput($fixture));
        $service->confirmPayment($payment, $fixture['owner']);
        $this->assertSame('100.000', $fixture['settlement']->fresh()->amount_due);
        $this->assertSame('90.000', $fixture['settlement']->fresh()->amount_paid);
        $this->assertSame(TeamMemberSettlement::STATUS_PAID, $fixture['settlement']->fresh()->status);
    }

    /**
     * @return array<string, mixed>
     */
    public function test_payment_rejects_mixed_team_currency_before_creating_transactions(): void
    {
        $fixture = $this->paymentFixture();
        Account::create(['created_by_user_id' => $fixture['owner']->id, 'finance_scope_id' => $fixture['team']->id,
            'name' => 'Wrong USD', 'currency' => 'USD', 'opening_balance' => '0']);
        $before = Transaction::query()->whereIn('finance_scope_id', [$fixture['team']->id, $fixture['personalScope']->id])->count();
        try {
            app(TeamSettlementPaymentService::class)->submitPayment(
                $fixture['settlement'], '10', $fixture['member'], $this->paymentInput($fixture),
            );
            $this->fail('Mixed Team currency must block settlement payment.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('team_account_id', $error->errors());
        }
        $this->assertSame($before, Transaction::query()->whereIn('finance_scope_id', [$fixture['team']->id, $fixture['personalScope']->id])->count());
        $this->assertSame(0, $fixture['settlement']->payments()->count());
    }

    private function paymentFixture(): array
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $teamService = app(TeamScopeService::class);
        $team = $teamService->createTeam($owner, ['name' => 'Payment Team']);
        $teamService->addAcceptedMember($team, $member);
        $personalScope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);

        $teamAccount = Account::create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'name' => 'Team Bank',
            'currency' => 'VND',
            'opening_balance' => '0.000',
        ]);
        $teamIncomeCategory = Category::create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'name' => 'Đóng góp',
            'type' => 'income',
        ]);
        $teamIncomeSubCategory = SubCategory::create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'category_id' => $teamIncomeCategory->id,
            'name' => 'Thanh toán settlement',
        ]);
        RoleCategoryPermission::firstOrCreate(['role_id' => $teamService->roleForKey($team, 'team-member')->id,
            'category_id' => $teamIncomeCategory->id]);
        RoleCategoryPermission::firstOrCreate(['role_id' => $teamService->roleForKey($team, 'team-owner')->id,
            'category_id' => $teamIncomeCategory->id]);
        $personalAccount = Account::create([
            'created_by_user_id' => $member->id,
            'finance_scope_id' => $personalScope->id,
            'name' => 'Ví cá nhân',
            'currency' => 'VND',
            'opening_balance' => '0.000',
        ]);
        $personalExpenseCategory = Category::create([
            'created_by_user_id' => $member->id,
            'finance_scope_id' => $personalScope->id,
            'name' => 'Hoạt động nhóm',
            'type' => 'expense',
        ]);
        $personalExpenseSubCategory = SubCategory::create([
            'created_by_user_id' => $member->id,
            'finance_scope_id' => $personalScope->id,
            'category_id' => $personalExpenseCategory->id,
            'name' => 'Thanh toán team',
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
        $expenseCategory = Category::create([
            'created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'name' => 'Settlement expense', 'type' => 'expense',
        ]);
        $expenseSubCategory = SubCategory::create([
            'created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'category_id' => $expenseCategory->id, 'name' => 'Settlement source',
        ]);
        RoleCategoryPermission::firstOrCreate(['role_id' => $teamService->roleForKey($team, 'team-owner')->id,
            'category_id' => $expenseCategory->id]);
        $expense = Transaction::create([
            'created_by_user_id' => $owner->id,
            'finance_scope_id' => $team->id,
            'account_id' => $teamAccount->id,
            'sub_category_id' => $expenseSubCategory->id,
            'global_sub_category_id' => $expenseSubCategory->id,
            'type' => 'expense', 'status' => 'settled',
            'name' => 'Settlement source expense', 'amount' => '100',
            'transaction_date' => '2026-07-10',
        ]);
        TeamTransactionSplit::create([
            'transaction_id' => $expense->id,
            'finance_scope_id' => $team->id,
            'member_user_id' => $member->id,
            'team_member_settlement_id' => $settlement->id,
            'created_by_user_id' => $owner->id,
            'amount' => '100', 'status' => 'included',
        ]);

        return compact(
            'owner',
            'member',
            'team',
            'personalScope',
            'teamAccount',
            'teamIncomeSubCategory',
            'personalAccount',
            'personalExpenseSubCategory',
            'batch',
            'settlement',
        );
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return array<string, mixed>
     */
    private function paymentInput(array $fixture): array
    {
        return [
            'idempotency_key' => (string) Str::uuid(),
            'team_account_id' => $fixture['teamAccount']->id,
            'team_sub_category_id' => $fixture['teamIncomeSubCategory']->id,
            'personal_account_id' => $fixture['personalAccount']->id,
            'personal_sub_category_id' => $fixture['personalExpenseSubCategory']->id,
            'paid_at' => '2026-08-02',
            'note' => 'Thanh toán settlement tháng 7.',
        ];
    }
}
