<?php

namespace App\Services\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Services\Finance\CurrencyConversionMath;
use App\Services\Finance\SettlementCurrencyAllocation;
use App\Services\Finance\TeamSplitCurrencyProjection;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Internal Team split conversion; subclasses explicitly opt into supported linked payments. */
class TeamSplitCurrencyChangeEngine implements CurrencyChangeEngine
{
    public function ready(): bool
    {
        return true;
    }

    protected function supportsPayments(): bool
    {
        return false;
    }

    public function hasSupportedPaymentLinks(FinanceScope $scope): bool
    {
        $payments = app(CurrencyChangeRows::class)->query($scope, 'team_settlement_payments')
            ->orderBy('id')->lockForUpdate()->get(['team_payment_transaction_id']);
        $links = DB::table('finance_operation_transactions as link')
            ->join('transactions as transaction', 'transaction.id', '=', 'link.transaction_id')
            ->where('transaction.finance_scope_id', $scope->id)->orderBy('link.id')->lockForUpdate()
            ->get(['link.transaction_id', 'link.role']);
        if ($payments->contains(fn ($payment): bool => $payment->team_payment_transaction_id === null)) return false;
        $contributions = app(ContributionCurrencyInspector::class)->transactionIds($scope);
        if ($contributions === null) return false;
        $expected = $payments->pluck('team_payment_transaction_id')->map(fn ($id): int => (int) $id)
            ->merge($contributions)->sort()->values()->all();
        $actual = $links->pluck('transaction_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();

        return $expected === $actual && ! $links->contains(fn ($link): bool => $link->role !== 'team_inflow');
    }

    public function apply(FinanceScope $scope, array $preview, int $runId): void
    {
        if (DB::transactionLevel() < 1 || $scope->type !== FinanceScopeType::Team || ($preview['exceptions'] ?? []) !== []) {
            throw new LogicException('A valid fenced Team conversion is required.');
        }
        $payments = app(CurrencyChangeRows::class)->query($scope, 'team_settlement_payments')->orderBy('id')->lockForUpdate()->get();
        $links = DB::table('finance_operation_transactions as link')
            ->join('transactions as transaction', 'transaction.id', '=', 'link.transaction_id')
            ->where('transaction.finance_scope_id', $scope->id)->orderBy('link.id')->lockForUpdate()
            ->get(['link.transaction_id', 'link.role']);
        if ($links->isNotEmpty() && ! $this->supportsPayments()) {
            throw new LogicException('Linked financial operations require the later two-ledger step.');
        }
        if ($this->supportsPayments() && ! $this->hasSupportedPaymentLinks($scope)) {
            throw new LogicException('Unsupported linked financial operation.');
        }
        $allowed = ['accounts', 'transactions', 'budgets', 'goals', 'goal_progress_history',
            'team_transaction_splits', 'team_settlement_batches', 'team_member_settlements', 'settlement_adjustments'];
        if ($this->supportsPayments()) array_push($allowed, 'team_settlement_payments', 'team_contributions');
        foreach ($preview['counts'] as $table => $count) {
            if (! in_array($table, $allowed, true)
                && $count !== 0) {
                throw new LogicException('Linked payments and contributions require the later Team step.');
            }
        }
        $inspection = app(TeamObligationCurrencyInspector::class)->inspect($scope, $preview['from'], current: true);
        if (app(CurrencyObligationPreview::class)->blocking($scope, $inspection) !== []) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $rows = app(CurrencyChangeRows::class)->query($scope, 'team_transaction_splits')->orderBy('id')->lockForUpdate()->get();
        $source = $rows->map(fn ($row): array => [
            'id' => (int) $row->id, 'transaction_id' => (int) $row->transaction_id,
            'settlement_id' => $row->team_member_settlement_id === null ? null : (int) $row->team_member_settlement_id,
            'amount' => (string) $row->amount, 'status' => $row->status,
        ])->all();
        $settlements = app(CurrencyChangeRows::class)->query($scope, 'team_member_settlements')->orderBy('id')->lockForUpdate()->get();
        $batches = app(CurrencyChangeRows::class)->query($scope, 'team_settlement_batches')->orderBy('id')->lockForUpdate()->get();
        $adjustments = app(CurrencyChangeRows::class)->query($scope, 'settlement_adjustments')->orderBy('id')->lockForUpdate()->get();
        $adjustmentSource = $adjustments->map(fn ($row): array => ['id' => (int) $row->id,
            'settlement_id' => (int) $row->team_member_settlement_id, 'amount' => (string) $row->amount])->all();
        $projection = app(TeamSplitCurrencyProjection::class)->project(
            $source, $preview['rate'], $preview['to'], $adjustmentSource, $inspection['closed_history']
        );
        foreach ($rows as $row) {
            if ($row->status === 'pending' && $row->team_member_settlement_id === null) {
                app(TeamSplitBasisWriter::class)->stageTeam($scope, $row, $projection['split_amounts'][(int) $row->id], $preview, $runId);
            }
        }
        $paymentPlans = [];
        $settlementPlans = [];
        $transactionOverrides = [];
        foreach ($settlements as $settlement) {
            if (isset($inspection['closed_history'][$settlement->id])) {
                $target = $projection['settlement_effective_due'][$settlement->id];
                $settlementPlans[$settlement->id] = ['team_paid' => $target, 'historical' => true];
                $recorded = $payments->where('settlement_id', $settlement->id);
                foreach ($this->historicalPayments($recorded, $settlement, $target, $preview) as $id => $item) {
                    $paymentPlans[$id] = $item;
                    $transactionOverrides[$item['team_transaction_id']] = $item['team_amount'];
                }
                continue;
            }
            if ((! $this->supportsPayments() && ! BigDecimal::of((string) $settlement->amount_paid)->isZero())
                || ! isset($projection['settlement_due'][(int) $settlement->id])
                || BigDecimal::of($projection['settlement_effective_due'][(int) $settlement->id])->isNegative()) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            if ($this->supportsPayments() || in_array($settlement->status, ['open', 'pending_confirmation', 'partial', 'overdue'], true)) {
                $personals = FinanceScope::withTrashed()->where('type', 'personal')->where('owner_user_id', $settlement->member_user_id)
                    ->orderBy('id')->lockForUpdate()->limit(2)->get();
                if ($personals->count() > 1) throw new ConflictHttpException(__('lang.scope_preview_changed'));
                $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $settlement->id)
                    ->orderByDesc('version')->lockForUpdate()->first();
                $basisId = $basis ? (int) $basis->id
                    : app(TeamSettlementBasisWriter::class)->createLegacy((int) $settlement->id, $scope, $personals->first(), $runId);
                $effective = BigDecimal::of((string) $settlement->amount_due);
                foreach ($adjustments->where('team_member_settlement_id', $settlement->id) as $adjustment) {
                    $effective = $effective->plus((string) $adjustment->amount);
                }
                $transitioned = $basis && ! $effective->minus((string) $settlement->amount_paid)
                    ->isEqualTo((string) $basis->team_remaining);
                if ($basis && ! empty(json_decode((string) $basis->source_evidence, true)['payment_components'])) {
                    $transitioned = true;
                }
                if ($basis && DB::table('team_settlement_manual_rates')->where('basis_id', $basis->id)->lockForUpdate()->exists()) {
                    $transitioned = true;
                }
                $nextId = $transitioned
                    ? app(TeamSettlementBasisWriter::class)->createNext($basisId, $runId)
                    : app(TeamSettlementProjectionWriter::class)->stage($basisId, $runId);
                $next = DB::table('team_settlement_currency_bases')->where('id', $nextId)->lockForUpdate()->first();
                if (! $next) throw new ConflictHttpException(__('lang.scope_preview_changed'));
                $evidence = json_decode((string) $next->source_evidence, true, flags: JSON_THROW_ON_ERROR);
                if ($transitioned) {
                    $settlementPayments = $payments->where('settlement_id', $settlement->id);
                    $paymentRows = $settlementPayments->map(fn ($payment): array => [
                        'id' => (int) $payment->id, 'status' => $payment->status, 'amount' => (string) $payment->amount,
                    ])->values()->all();
                    $allocated = app(SettlementCurrencyAllocation::class)->allocate(
                        (string) $effective, $projection['settlement_effective_due'][(int) $settlement->id], $paymentRows, $preview['to'],
                        allowVerifiedZero: true
                    );
                    $evidence['team_paid'] = $allocated['paid'];
                    $evidence['payment_projections'] = [];
                    foreach ($settlementPayments as $payment) {
                        $amount = $payment->status === 'confirmed'
                            ? $allocated['payments'][(int) $payment->id]
                            : app(CurrencyConversionMath::class)->convert((string) $payment->amount, $preview['rate'], $preview['to']);
                        if ($payment->status === 'pending_confirmation') {
                            $componentReservation = collect($evidence['component_payment_projections'] ?? [])
                                ->firstWhere('payment_id', (int) $payment->id);
                            if ($componentReservation) $amount = (string) $componentReservation['team_amount'];
                            else {
                                $reservation = DB::table('team_settlement_currency_allocations')->where('basis_id', $nextId)
                                    ->where('payment_id', $payment->id)->lockForUpdate()->first();
                                if (! $reservation) throw new ConflictHttpException(__('lang.scope_preview_changed'));
                                $amount = (string) $reservation->team_amount;
                            }
                        }
                        $evidence['payment_projections'][] = ['id' => (int) $payment->id, 'status' => $payment->status,
                            'team_transaction_id' => (int) $payment->team_payment_transaction_id, 'team_amount' => $amount];
                    }
                }
                $settlementPlans[(int) $settlement->id] = $evidence;
                foreach (($evidence['payment_projections'] ?? []) as $item) {
                    $paymentPlans[(int) $item['id']] = $item;
                    $transactionOverrides[(int) $item['team_transaction_id']] = $item['team_amount'];
                }
                $newPaid = $evidence['team_paid'] ?? '0.000';
                if (! BigDecimal::of((string) $next->team_remaining)->plus($newPaid)
                    ->isEqualTo($projection['settlement_effective_due'][(int) $settlement->id])) {
                    throw new ConflictHttpException(__('lang.scope_preview_changed'));
                }
            }
        }
        if ($this->supportsPayments() && count($paymentPlans) !== $payments->count()) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }

        app(StandaloneCurrencyChangeEngine::class)->applyLedger($scope, $preview, $runId, $transactionOverrides);
        if ($this->supportsPayments()) {
            foreach (app(CurrencyChangeRows::class)->query($scope, 'team_contributions')->orderBy('id')->lockForUpdate()->get() as $row) {
                $before = ['amount' => (string) $row->amount];
                $after = ['amount' => app(CurrencyConversionMath::class)->convert($before['amount'], $preview['rate'], $preview['to'])];
                if (! BigDecimal::of($before['amount'])->isEqualTo($after['amount'])) {
                    $updated = DB::table('team_contributions')->where('id', $row->id)->where('finance_scope_id', $scope->id)
                        ->where('amount', $row->amount)->update(['amount' => $after['amount']]);
                    if ($updated !== 1) throw new ConflictHttpException(__('lang.scope_preview_changed'));
                }
                $this->audit($scope, $runId, 'team_contributions', (int) $row->id, $before, $after);
            }
        }
        foreach ($rows as $row) {
            $before = ['amount' => (string) $row->amount, 'status' => $row->status,
                'currency_generation' => (int) ($row->currency_generation ?? 1),
                'transaction_id' => (int) $row->transaction_id, 'member_user_id' => (int) $row->member_user_id,
                'team_member_settlement_id' => $row->team_member_settlement_id === null ? null : (int) $row->team_member_settlement_id];
            $after = [...$before, 'amount' => $projection['split_amounts'][(int) $row->id]];
            if (! BigDecimal::of($before['amount'])->isEqualTo($after['amount'])) {
                $updated = DB::table('team_transaction_splits')->where('id', $row->id)->where('finance_scope_id', $scope->id)
                    ->where('amount', $row->amount)->where('status', $row->status)->update(['amount' => $after['amount']]);
                if ($updated !== 1) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $this->audit($scope, $runId, 'team_transaction_splits', (int) $row->id, $before, $after);
        }
        foreach ($adjustments as $row) {
            $before = ['amount' => (string) $row->amount, 'team_member_settlement_id' => (int) $row->team_member_settlement_id,
                'approved_by_user_id' => (int) $row->approved_by_user_id, 'reason' => $row->reason];
            $after = [...$before, 'amount' => $projection['adjustment_amounts'][(int) $row->id]];
            if (! BigDecimal::of($before['amount'])->isEqualTo($after['amount'])) {
                $updated = DB::table('settlement_adjustments')->where('id', $row->id)->where('amount', $row->amount)
                    ->update(['amount' => $after['amount']]);
                if ($updated !== 1) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $this->audit($scope, $runId, 'settlement_adjustments', (int) $row->id, $before, $after);
        }
        foreach ($settlements as $row) {
            $before = ['amount_due' => (string) $row->amount_due, 'amount_paid' => (string) $row->amount_paid, 'status' => $row->status,
                'batch_id' => (int) $row->batch_id, 'member_user_id' => (int) $row->member_user_id];
            $after = [...$before, 'amount_due' => $projection['settlement_due'][(int) $row->id],
                'amount_paid' => $settlementPlans[(int) $row->id]['team_paid'] ?? '0.000'];
            if ($settlementPlans[(int) $row->id]['historical'] ?? false) {
                $after['closure_source'] = 'stored_paid_totals';
            }
            if (! BigDecimal::of($before['amount_due'])->isEqualTo($after['amount_due'])
                || ! BigDecimal::of($before['amount_paid'])->isEqualTo($after['amount_paid'])) {
                $updated = DB::table('team_member_settlements')->where('id', $row->id)->where('finance_scope_id', $scope->id)
                    ->where('amount_due', $row->amount_due)->where('amount_paid', $row->amount_paid)
                    ->where('status', $row->status)->update(['amount_due' => $after['amount_due'], 'amount_paid' => $after['amount_paid']]);
                if ($updated !== 1) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $this->audit($scope, $runId, 'team_member_settlements', (int) $row->id, $before, $after);
        }
        foreach ($payments as $row) {
            $plan = $paymentPlans[(int) $row->id] ?? null;
            if (! $plan || $plan['status'] !== $row->status
                || (int) $plan['team_transaction_id'] !== (int) $row->team_payment_transaction_id) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $before = ['amount' => (string) $row->amount, 'status' => $row->status,
                'settlement_id' => (int) $row->settlement_id, 'finance_operation_id' => (int) $row->finance_operation_id,
                'team_payment_transaction_id' => (int) $row->team_payment_transaction_id,
                'personal_transaction_id' => (int) $row->personal_transaction_id];
            $after = [...$before, 'amount' => $plan['team_amount']];
            if (! BigDecimal::of($before['amount'])->isEqualTo($after['amount'])) {
                $updated = DB::table('team_settlement_payments')->where('id', $row->id)->where('finance_scope_id', $scope->id)
                    ->where('amount', $row->amount)->where('status', $row->status)->update(['amount' => $after['amount']]);
                if ($updated !== 1) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $this->audit($scope, $runId, 'team_settlement_payments', (int) $row->id, $before, $after);
        }
        foreach ($batches as $row) {
            if ($row->currency !== $preview['from']) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            $before = ['currency' => $row->currency, 'status' => $row->status, 'period_start' => (string) $row->period_start,
                'period_end' => (string) $row->period_end, 'closed_at' => $row->closed_at,
                'closed_by_user_id' => $row->closed_by_user_id === null ? null : (int) $row->closed_by_user_id];
            $after = [...$before, 'currency' => $preview['to']];
            $updated = DB::table('team_settlement_batches')->where('id', $row->id)->where('finance_scope_id', $scope->id)
                ->where('currency', $row->currency)->where('status', $row->status)->update(['currency' => $preview['to']]);
            if ($updated !== 1) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            $this->audit($scope, $runId, 'team_settlement_batches', (int) $row->id, $before, $after);
        }
    }

    /** Do not fill gaps in historical payment records or assign their residual to a real payment. */
    private function historicalPayments(\Illuminate\Support\Collection $payments, object $settlement, string $target, array $preview): array
    {
        if (BigDecimal::of($target)->isNegative()) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        $confirmed = [];
        $sum = BigDecimal::zero();
        foreach ($payments as $payment) {
            if ($payment->status === 'confirmed' && BigDecimal::of((string) $payment->amount)->isPositive()) {
                $confirmed[] = ['id' => (int) $payment->id, 'amount' => (string) $payment->amount, 'status' => 'confirmed'];
                $sum = $sum->plus((string) $payment->amount);
            }
        }
        $amounts = $confirmed && $sum->isEqualTo((string) $settlement->amount_paid)
            ? app(SettlementCurrencyAllocation::class)->allocate((string) $sum, $target, $confirmed, $preview['to'])['payments']
            : [];
        $plans = [];
        foreach ($payments as $payment) {
            $plans[$payment->id] = [
                'status' => $payment->status,
                'team_transaction_id' => (int) $payment->team_payment_transaction_id,
                'team_amount' => $amounts[$payment->id] ?? app(CurrencyConversionMath::class)
                    ->convert((string) $payment->amount, $preview['rate'], $preview['to']),
            ];
        }

        return $plans;
    }

    private function audit(FinanceScope $scope, int $runId, string $table, int $id, array $before, array $after): void
    {
        $now = now();
        DB::table('migration_items')->insert([
            'migration_run_id' => $runId, 'source_table' => $table, 'source_key' => (string) $id,
            'target_scope_key' => (string) $scope->id, 'target_table' => $table, 'target_key' => (string) $id,
            'rule_version' => 'currency-1', 'source_fingerprint' => app(CurrencyAuditFingerprint::class)->for($before),
            'status' => 'applied', 'before_data' => json_encode($before, JSON_THROW_ON_ERROR),
            'after_data' => json_encode($after, JSON_THROW_ON_ERROR), 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
}
