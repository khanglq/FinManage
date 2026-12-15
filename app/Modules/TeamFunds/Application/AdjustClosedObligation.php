<?php

namespace App\Modules\TeamFunds\Application;

use App\Finance\FinanceContext;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\FinanceScopeMember;
use App\Models\TeamMemberSettlement;
use App\Models\TeamSettlementBatch;
use App\Models\TeamSettlementPayment;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\MoneyAmountPrecision;
use App\Services\Finance\TransactionCurrencyReader;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use App\Services\Teams\TeamCurrencyGuard;
use App\Services\Teams\TeamSettlementService;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class AdjustClosedObligation
{
    public function handle(User $approver, TeamMemberSettlement $debt, string $delta, string $reason, string $key): object
    {
        $reason = trim($reason);
        if (! preg_match('/^-?\d{1,15}(?:\.\d{1,3})?$/', $delta) || BigDecimal::of($delta)->isZero()) {
            throw ValidationException::withMessages(['amount' => __('lang.team_settlement_amount_invalid')]);
        }
        if ($reason === '' || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['reason' => __('lang.team_settlement_adjustment_reason_invalid')]);
        }
        if (! Str::isUuid($key)) {
            throw ValidationException::withMessages(['idempotency_key' => __('lang.team_settlement_adjustment_key_invalid')]);
        }
        $amount = BigDecimal::of($delta)->toScale(3);

        return DB::transaction(function () use ($approver, $debt, $amount, $reason, $key): object {
            $team = app(TeamCurrencyGuard::class)->lockTeam((int) $debt->finance_scope_id);
            $guard = app(ImportAuthorizationSnapshotGuard::class);
            $grants = $guard->lockAndVerify($approver, (int) $team->id, 'adjustment');
            abort_unless(User::query()->whereKey($approver->id)->where('status', 'active')->lockForUpdate()->exists()
                && FinanceScopeMember::query()->where('finance_scope_id', $team->id)->where('user_id', $approver->id)
                    ->where('status', 'active')->lockForUpdate()->exists()
                && app(ScopedPermissionReadLock::class)->allows($approver, $team, 'teams.settlements.manage'), 403);
            $locked = TeamMemberSettlement::query()->where('finance_scope_id', $team->id)->lockForUpdate()->findOrFail($debt->id);
            $batch = TeamSettlementBatch::query()->where('finance_scope_id', $team->id)->lockForUpdate()->findOrFail($locked->batch_id);
            if (! in_array($batch->status, [TeamSettlementBatch::STATUS_CLOSED, TeamSettlementBatch::STATUS_SETTLING, TeamSettlementBatch::STATUS_SETTLED], true)) {
                throw ValidationException::withMessages(['adjustment' => __('lang.team_settlement_adjustment_closed_only')]);
            }
            $currency = strtoupper(trim((string) $batch->currency));
            $splits = $locked->splits()->with('transaction')->orderBy('id')->lockForUpdate()->get();
            if ($currency === '' || $splits->isEmpty()) {
                throw ValidationException::withMessages(['adjustment' => __('lang.team_settlement_currency_error')]);
            }
            $guard->lockMasters([], $splits->map(fn ($split): int => (int) $split->transaction?->sub_category_id)->all(), $grants);
            foreach ($splits as $split) {
                $transaction = $split->transaction;
                if (! $transaction || app(TransactionCurrencyReader::class)->historical($transaction) !== $currency) {
                    throw ValidationException::withMessages(['adjustment' => __('lang.team_settlement_currency_error')]);
                }
                app(CategoryScopeService::class)->includingArchived()->authorizeTransaction($approver, $transaction, FinanceContext::team($team));
            }
            app(TeamCurrencyGuard::class)->inspect($team, $currency, 'adjustment');
            app(MoneyAmountPrecision::class)->assertAllowed((string) $amount, $currency);
            $adjustments = DB::table('settlement_adjustments')->where('team_member_settlement_id', $locked->id)
                ->orderBy('id')->lockForUpdate()->get();
            $existing = $adjustments->firstWhere('idempotency_key', $key);
            if ($existing) {
                if ((int) $existing->approved_by_user_id !== (int) $approver->id
                    || ! BigDecimal::of($existing->amount)->isEqualTo($amount) || $existing->reason !== $reason) {
                    throw new ConflictHttpException(__('lang.adjustment_key_conflict'));
                }

                return $existing;
            }
            $newDue = $adjustments->reduce(fn (BigDecimal $total, $row): BigDecimal => $total->plus($row->amount), BigDecimal::of($locked->amount_due))->plus($amount);
            $pending = TeamSettlementPayment::query()->where('settlement_id', $locked->id)
                ->where('status', TeamSettlementPayment::STATUS_PENDING_CONFIRMATION)->orderBy('id')->lockForUpdate()->get()
                ->reduce(fn (BigDecimal $total, TeamSettlementPayment $payment): BigDecimal => $total->plus($payment->amount), BigDecimal::zero());
            $paid = BigDecimal::of($locked->amount_paid);
            if ($newDue->isLessThan($paid->plus($pending)) || $newDue->isGreaterThan('999999999999999.999')) {
                throw ValidationException::withMessages(['amount' => __('lang.team_settlement_adjustment_below_reserved')]);
            }
            $id = DB::table('settlement_adjustments')->insertGetId(['team_member_settlement_id' => $locked->id,
                'approved_by_user_id' => $approver->id, 'amount' => (string) $amount, 'reason' => $reason,
                'idempotency_key' => $key, 'created_at' => now(), 'updated_at' => now()]);
            $locked->update(['status' => match (true) {
                ! $pending->isZero() => TeamMemberSettlement::STATUS_PENDING_CONFIRMATION,
                $paid->isEqualTo($newDue) => TeamMemberSettlement::STATUS_PAID,
                $paid->isZero() => TeamMemberSettlement::STATUS_OPEN,
                default => TeamMemberSettlement::STATUS_PARTIAL,
            }]);
            app(TeamSettlementService::class)->refreshBatchStatus($batch);

            return DB::table('settlement_adjustments')->find($id);
        });
    }
}
