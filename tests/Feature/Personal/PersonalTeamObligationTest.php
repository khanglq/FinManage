<?php

namespace Tests\Feature\Personal;

use App\Enums\FinanceOperationStatus;
use App\Enums\FinanceOperationTransactionRole;
use App\Enums\FinanceOperationType;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceOperation;
use App\Models\FinanceOperationTransaction;
use App\Models\FinanceScopeMember;
use App\Models\SubCategory;
use App\Models\TeamMemberSettlement;
use App\Models\TeamSettlementBatch;
use App\Models\TeamSettlementPayment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Finance\OperationLegGuard;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Teams\TeamScopeService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PersonalTeamObligationTest extends TestCase
{
    use RefreshDatabase;

    public function test_former_member_sees_only_own_obligation_and_remaining_available_amount(): void
    {
        $this->seed(PermissionSeeder::class);
        $owner = User::factory()->create(['status' => 'active']);
        $member = User::factory()->create(['status' => 'active']);
        $other = User::factory()->create(['status' => 'active']);
        $teams = app(TeamScopeService::class);
        $team = $teams->createTeam($owner, ['name' => 'Obligation test']);
        $teams->addAcceptedMember($team, $member);
        $teams->addAcceptedMember($team, $other);
        $personal = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $teamAccount = Account::create(['created_by_user_id' => $owner->id, 'finance_scope_id' => $team->id,
            'name' => 'Team', 'currency' => 'VND', 'opening_balance' => '0']);
        $personalAccount = Account::create(['created_by_user_id' => $member->id, 'finance_scope_id' => $personal->id,
            'name' => 'Personal', 'currency' => 'VND', 'opening_balance' => '100000']);
        $teamCategory = Category::create(['finance_scope_id' => $team->id, 'name' => 'Team income', 'type' => 'income']);
        $personalCategory = Category::create(['finance_scope_id' => $personal->id, 'name' => 'Personal expense', 'type' => 'expense']);
        $teamLeaf = SubCategory::create(['finance_scope_id' => $team->id, 'category_id' => $teamCategory->id, 'name' => 'Team income']);
        $personalLeaf = SubCategory::create(['finance_scope_id' => $personal->id, 'category_id' => $personalCategory->id, 'name' => 'Personal expense']);
        $batch = TeamSettlementBatch::create(['finance_scope_id' => $team->id, 'period_start' => '2026-11-01',
            'period_end' => '2026-11-30', 'currency' => 'VND', 'status' => 'settling', 'closed_by_user_id' => $owner->id, 'closed_at' => now()]);
        $debt = TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $team->id, 'member_user_id' => $member->id,
            'amount_due' => '100000', 'amount_paid' => '30000', 'status' => 'pending_confirmation']);
        TeamMemberSettlement::create(['batch_id' => $batch->id, 'finance_scope_id' => $team->id, 'member_user_id' => $other->id,
            'amount_due' => '900000', 'amount_paid' => '0', 'status' => 'open']);
        $teamLeg = Transaction::create(['created_by_user_id' => $member->id, 'finance_scope_id' => $team->id,
            'account_id' => $teamAccount->id, 'sub_category_id' => $teamLeaf->id, 'type' => 'income',
            'status' => 'pending_confirmation', 'name' => 'Pending team leg', 'amount' => '20000', 'transaction_date' => '2026-12-01']);
        $personalLeg = Transaction::create(['created_by_user_id' => $member->id, 'finance_scope_id' => $personal->id,
            'account_id' => $personalAccount->id, 'sub_category_id' => $personalLeaf->id, 'type' => 'expense',
            'status' => 'settled', 'name' => 'Pending personal leg', 'amount' => '20000', 'transaction_date' => '2026-12-01']);
        TeamSettlementPayment::create(['settlement_id' => $debt->id, 'finance_scope_id' => $team->id, 'member_user_id' => $member->id,
            'amount' => '20000', 'status' => 'pending_confirmation', 'team_payment_transaction_id' => $teamLeg->id,
            'personal_transaction_id' => $personalLeg->id, 'initiated_by_user_id' => $member->id, 'paid_at' => '2026-12-01']);
        FinanceScopeMember::query()->where('finance_scope_id', $team->id)->where('user_id', $member->id)->update(['status' => 'left']);

        $this->actingAs($member)->get('/personal/finance/team-payments')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Personal/TeamPayments/Index')
                ->has('obligations', 1)->where('obligations.0.id', $debt->id)
                ->where('obligations.0.amount_due', '100000.000')->where('obligations.0.amount_paid', '30000.000')
                ->where('obligations.0.amount_pending', '20000.000')->where('obligations.0.amount_available', '50000.000'));
        DB::table('settlement_adjustments')->insert(['team_member_settlement_id' => $debt->id, 'approved_by_user_id' => $owner->id,
            'amount' => '-10000', 'reason' => 'Approved adjustment', 'idempotency_key' => 'b08-adjustment',
            'created_at' => now(), 'updated_at' => now()]);
        $this->get('/personal/finance/team-payments')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('obligations.0.amount_adjustment', '-10000.000')->where('obligations.0.amount_available', '40000.000'));
        $this->get("/teams/{$team->code}")->assertNotFound();
    }

    public function test_operation_leg_amount_cannot_change_when_large_usd_values_round_to_the_same_float(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite may round USD cents at extremely large amounts; accepted for local use.');
        }
        $this->seed(PermissionSeeder::class);
        $member = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $scope->update(['currency_code' => 'USD']);
        $account = Account::create(['created_by_user_id' => $member->id, 'finance_scope_id' => $scope->id,
            'name' => 'USD', 'currency' => 'USD', 'opening_balance' => '0']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Expense']);
        $transaction = Transaction::create(['created_by_user_id' => $member->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'USD leg', 'amount' => '100000000000000.01', 'transaction_date' => '2026-11-20']);
        $operation = FinanceOperation::create(['type' => FinanceOperationType::TeamContribution,
            'status' => FinanceOperationStatus::PendingConfirmation, 'idempotency_key' => (string) Str::uuid(),
            'initiated_by_user_id' => $member->id, 'occurred_at' => now()]);
        FinanceOperationTransaction::create(['finance_operation_id' => $operation->id, 'transaction_id' => $transaction->id,
            'role' => FinanceOperationTransactionRole::PersonalOutflow]);
        $this->actingAs($member)->putJson("/personal/finance/transactions/{$transaction->id}", [
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'name' => 'USD leg',
            'amount' => '100000000000000.02', 'transaction_date' => '2026-11-20', 'due_date' => null, 'reference' => null,
        ])->assertUnprocessable()->assertJsonValidationErrors('transaction');
        $this->assertSame('100000000000000.010', $transaction->fresh()->amount);
    }

    public function test_attaching_an_operation_leg_rechecks_the_current_amount_under_lock(): void
    {
        $this->seed(PermissionSeeder::class);
        $member = User::factory()->create(['status' => 'active']);
        $scope = app(PersonalFinanceScopeService::class)->getOrCreateForUser($member);
        $account = Account::create(['created_by_user_id' => $member->id, 'finance_scope_id' => $scope->id,
            'name' => 'VND', 'currency' => 'VND', 'opening_balance' => '0']);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => 'Expense', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => 'Expense']);
        $transaction = Transaction::create(['created_by_user_id' => $member->id, 'finance_scope_id' => $scope->id,
            'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'type' => 'expense', 'status' => 'settled',
            'name' => 'Changed leg', 'amount' => '101', 'transaction_date' => '2026-11-20']);
        $operation = FinanceOperation::create(['type' => FinanceOperationType::TeamContribution,
            'status' => FinanceOperationStatus::PendingConfirmation, 'idempotency_key' => (string) Str::uuid(),
            'initiated_by_user_id' => $member->id, 'occurred_at' => now()]);
        try {
            DB::transaction(fn () => app(OperationLegGuard::class)->attach($operation, $transaction, FinanceOperationTransactionRole::PersonalOutflow,
                $scope->id, $member->id, '100', 'VND', 'settled'));
            $this->fail('An operation must not attach a transaction whose amount changed.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('transaction', $error->errors());
        }
        $this->assertSame(0, $operation->transactionLinks()->count());
        $this->assertSame('101.000', $transaction->fresh()->amount);
    }
}
