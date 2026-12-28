<?php

namespace App\Services\Scopes;

use App\Models\FinanceScope;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/** Reconcile Team split and settlement amounts without disclosing member details. */
final class TeamObligationCurrencyInspector
{
    /** Internal result; entity IDs and evidence must be filtered by caller permissions. */
    public function inspect(FinanceScope $team, ?string $currency, bool $current = false): array
    {
        if ($current && DB::transactionLevel() < 1) throw new \LogicException('Current inspection requires a transaction.');
        $splits = DB::table('team_transaction_splits as split')
            ->leftJoin('transactions as txn', 'txn.id', '=', 'split.transaction_id')
            ->where('split.finance_scope_id', $team->id)->orderBy('split.id')
            ->when($current, fn ($query) => $query->lockForUpdate())->get(['split.id', 'split.transaction_id', 'split.member_user_id', 'split.team_member_settlement_id', 'split.amount',
                'split.status', 'txn.finance_scope_id as txn_scope', 'txn.currency_snapshot', 'txn.amount as txn_amount', 'txn.type as txn_type'])->map(fn ($row) => (array) $row)->all();
        $settlements = DB::table('team_member_settlements as settlement')
            ->leftJoin('team_settlement_batches as batch', 'batch.id', '=', 'settlement.batch_id')
            ->where('settlement.finance_scope_id', $team->id)->orderBy('settlement.id')
            ->when($current, fn ($query) => $query->lockForUpdate())->get(['settlement.id', 'settlement.member_user_id', 'settlement.amount_due', 'settlement.amount_paid',
                'settlement.status', 'batch.finance_scope_id as batch_scope', 'batch.currency'])
            ->map(fn ($row) => (array) $row)->all();
        $ids = array_column($settlements, 'id');
        $adjustments = DB::table('settlement_adjustments')->whereIn('team_member_settlement_id', $ids)
            ->orderBy('id')->when($current, fn ($query) => $query->lockForUpdate())->get(['id', 'team_member_settlement_id', 'amount'])->map(fn ($row) => (array) $row)->all();
        $payments = DB::table('team_settlement_payments as payment')
            ->leftJoin('finance_operations as operation', 'operation.id', '=', 'payment.finance_operation_id')
            ->where('payment.finance_scope_id', $team->id)->orderBy('payment.id')
            ->when($current, fn ($query) => $query->lockForUpdate())->get(['payment.id', 'payment.settlement_id', 'payment.finance_operation_id', 'payment.member_user_id', 'payment.amount',
                'payment.status', 'payment.team_payment_transaction_id', 'payment.personal_transaction_id',
                'operation.status as operation_status', 'operation.type as operation_type'])->map(fn ($row) => (array) $row)->all();
        $paymentLinks = DB::table('finance_operation_transactions as link')
            ->leftJoin('transactions as txn', 'txn.id', '=', 'link.transaction_id')
            ->leftJoin('finance_scopes as scope', 'scope.id', '=', 'txn.finance_scope_id')
            ->whereIn('link.finance_operation_id', array_column($payments, 'finance_operation_id'))
            ->orderBy('link.id')->when($current, fn ($query) => $query->lockForUpdate())->get(['link.id', 'link.finance_operation_id', 'link.role', 'link.transaction_id',
                'txn.finance_scope_id', 'txn.amount', 'txn.type as txn_type', 'txn.status as txn_status',
                'txn.currency_snapshot', 'scope.type as scope_type', 'scope.owner_user_id', 'scope.currency_code as scope_currency'])
            ->map(fn ($row) => (array) $row)->all();
        $zeroIds = collect($splits)->filter(fn (array $row): bool => BigDecimal::of((string) $row['amount'])->isZero())
            ->pluck('id')->map(fn ($id): string => (string) $id)->all();
        $zeroProofs = [];
        if ($zeroIds !== []) {
            $audits = DB::table('migration_items as item')->join('migration_runs as run', 'run.id', '=', 'item.migration_run_id')
                ->where('run.scope_id', $team->id)->where('run.run_type', 'currency_change')->where('run.status', 'published')
                ->where('item.source_table', 'team_transaction_splits')->where('item.status', 'applied')
                ->where('item.target_scope_key', (string) $team->id)->whereIn('item.source_key', $zeroIds)
                ->orderByDesc('item.id')->when($current, fn ($query) => $query->lockForUpdate())
                ->get(['item.id', 'item.source_key', 'item.before_data', 'item.after_data', 'item.source_fingerprint', 'run.options']);
            $seenZeros = [];
            foreach ($audits as $audit) {
                $key = (string) $audit->source_key;
                if (isset($seenZeros[$key])) continue;
                $seenZeros[$key] = true;
                $before = json_decode((string) $audit->before_data, true);
                $after = json_decode((string) $audit->after_data, true);
                $options = json_decode((string) $audit->options, true);
                $amount = is_array($after) ? ($after['amount'] ?? null) : null;
                if (is_array($before) && is_string($audit->source_fingerprint)
                    && hash_equals($audit->source_fingerprint, app(CurrencyAuditFingerprint::class)->for($before))
                    && is_string($amount) && preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $amount)
                    && BigDecimal::of($amount)->isZero() && ($options['to'] ?? null) === $currency) {
                    $zeroProofs[$key] = (int) $audit->id;
                }
            }
        }
        $issues = [];
        $closed = [];
        $mark = static function (string $code, string $entity, int $id, ?int $settlementId = null) use (&$issues): void {
            $issues[] = ['code' => $code, 'entity' => $entity, 'id' => $id, 'settlement_id' => $settlementId];
        };
        foreach ($splits as $split) {
            if ($currency === null || (int) $split['txn_scope'] !== (int) $team->id
                || strtoupper((string) $split['currency_snapshot']) !== $currency || $split['txn_type'] !== 'expense'
                || BigDecimal::of((string) $split['amount'])->isNegative()
                || (BigDecimal::of((string) $split['amount'])->isZero() && ! isset($zeroProofs[(string) $split['id']]))
                || ! in_array($split['status'], ['pending', 'included', 'waived', 'voided', 'superseded'], true)
                || ($split['status'] === 'included' && ! in_array($split['team_member_settlement_id'], $ids))) {
                $mark('split_unreconciled', 'split', (int) $split['id'],
                    $split['team_member_settlement_id'] === null ? null : (int) $split['team_member_settlement_id']);
            }
        }
        foreach (collect($splits)->whereIn('status', ['pending', 'included', 'waived'])->groupBy('transaction_id') as $group) {
            $total = BigDecimal::zero();
            foreach ($group as $row) $total = $total->plus((string) $row['amount']);
            if (! $total->isEqualTo((string) ($group->first()['txn_amount'] ?? '0'))) {
                foreach ($group as $row) {
                    $mark('split_total_mismatch', 'split', (int) $row['id'],
                        $row['team_member_settlement_id'] === null ? null : (int) $row['team_member_settlement_id']);
                }
            }
        }
        foreach ($settlements as $settlement) {
            $matching = collect($splits)->where('team_member_settlement_id', $settlement['id']);
            $sum = BigDecimal::zero();
            foreach ($matching as $split) {
                if ($split['status'] !== 'included' || (int) $split['member_user_id'] !== (int) $settlement['member_user_id']) {
                    $mark('settlement_split_mismatch', 'split', (int) $split['id'], (int) $settlement['id']);
                }
                $sum = $sum->plus((string) $split['amount']);
            }
            if ($currency === null || (int) $settlement['batch_scope'] !== (int) $team->id
                || strtoupper((string) $settlement['currency']) !== $currency || $matching->isEmpty()
                || ! $sum->isEqualTo((string) $settlement['amount_due'])) {
                $mark('settlement_due_unreconciled', 'settlement', (int) $settlement['id'], (int) $settlement['id']);
            }
            $due = BigDecimal::of((string) $settlement['amount_due']);
            foreach (collect($adjustments)->where('team_member_settlement_id', $settlement['id']) as $adjustment) $due = $due->plus((string) $adjustment['amount']);
            $paid = BigDecimal::zero();
            foreach (collect($payments)->where('settlement_id', $settlement['id'])->where('status', 'confirmed') as $payment) $paid = $paid->plus((string) $payment['amount']);
            if (! $paid->isEqualTo((string) $settlement['amount_paid']) || $due->isLessThan($paid)) {
                $mark('settlement_paid_unreconciled', 'settlement', (int) $settlement['id'], (int) $settlement['id']);
            }
            $pending = BigDecimal::zero();
            foreach (collect($payments)->where('settlement_id', $settlement['id'])->where('status', 'pending_confirmation') as $payment) {
                $pending = $pending->plus((string) $payment['amount']);
            }
            if ($due->isLessThan($paid->plus($pending))) {
                $mark('settlement_pending_exceeds_due', 'settlement', (int) $settlement['id'], (int) $settlement['id']);
            }
            if ($settlement['status'] === 'paid') {
                $id = (int) $settlement['id'];
                // A label alone cannot hide an outstanding balance or an unconfirmed payment.
                if ($due->isNegative() || ! $due->isEqualTo((string) $settlement['amount_paid'])
                    || (int) $settlement['batch_scope'] !== (int) $team->id || $settlement['currency'] !== $currency
                    || collect($payments)->where('settlement_id', $id)->contains('status', 'pending_confirmation')) {
                    $mark('settlement_not_fully_closed', 'settlement', $id, $id);
                } else {
                    $closed[$id] = (string) $settlement['amount_due'];
                }
            }
        }
        foreach ($payments as $payment) {
            $settlement = collect($settlements)->firstWhere('id', $payment['settlement_id']);
            $links = collect($paymentLinks)->where('finance_operation_id', $payment['finance_operation_id']);
            $teamLinks = $links->where('role', 'team_inflow')->values();
            $personalLinks = $links->where('role', 'personal_outflow')->values();
            if (! $settlement || (int) $settlement['member_user_id'] !== (int) $payment['member_user_id']
                || ! in_array($payment['status'], ['pending_confirmation', 'confirmed', 'rejected'], true)
                || $payment['operation_type'] !== 'team_settlement_payment'
                || $payment['operation_status'] !== $payment['status']
                || BigDecimal::of((string) $payment['amount'])->isNegative()
                || $teamLinks->count() !== 1 || $personalLinks->count() !== 1 || $links->count() !== 2) {
                unset($closed[(int) $payment['settlement_id']]);
                $mark('payment_unreconciled', 'payment', (int) $payment['id'],
                    $payment['settlement_id'] === null ? null : (int) $payment['settlement_id']);
                continue;
            }
            $a = $teamLinks[0];
            $b = $personalLinks[0];
            $publishedBasis = DB::table('team_settlement_currency_bases as basis')
                ->join('migration_runs as run', 'run.id', '=', 'basis.migration_run_id')
                ->where('basis.settlement_id', $payment['settlement_id'])->where('run.status', 'published')
                ->when($current, fn ($query) => $query->lockForUpdate())->exists();
            $legacyEqual = BigDecimal::of((string) $payment['amount'])->isGreaterThan(0)
                && ! $publishedBasis
                && strtoupper((string) $b['currency_snapshot']) === $currency
                && BigDecimal::of((string) ($b['amount'] ?? '0'))->isEqualTo((string) $payment['amount']);
            $convertedProof = ! $legacyEqual && $currency !== null
                && app(ConvertedSettlementPaymentProof::class)->valid($payment, $a, $b, (int) $team->id, $currency, $current);
            if ((int) $a['transaction_id'] !== (int) $payment['team_payment_transaction_id']
                || (int) $b['transaction_id'] !== (int) $payment['personal_transaction_id']
                || (int) $a['finance_scope_id'] !== (int) $team->id || $b['scope_type'] !== 'personal'
                || $a['txn_type'] !== 'income' || $b['txn_type'] !== 'expense' || $b['txn_status'] !== 'settled'
                || $a['txn_status'] !== match ($payment['status']) { 'confirmed' => 'settled', 'rejected' => 'rejected', default => 'pending_confirmation' }
                || (int) $b['owner_user_id'] !== (int) $payment['member_user_id']
                || $currency === null || strtoupper((string) $a['currency_snapshot']) !== $currency
                || $b['currency_snapshot'] !== $b['scope_currency']
                || ! BigDecimal::of((string) ($a['amount'] ?? '0'))->isEqualTo((string) $payment['amount'])) {
                unset($closed[(int) $payment['settlement_id']]);
                $mark('payment_legs_unreconciled', 'payment', (int) $payment['id'], (int) $payment['settlement_id']);
            } elseif (! $legacyEqual && ! $convertedProof) {
                // Cross-ledger evidence may be absent in legacy history. A broken published proof is different.
                if ($publishedBasis) unset($closed[(int) $payment['settlement_id']]);
                $mark('payment_legs_unreconciled', 'payment', (int) $payment['id'], (int) $payment['settlement_id']);
            }
        }

        $history = array_intersect_key($closed, array_flip(array_filter(array_column($issues, 'settlement_id'))));

        return ['valid' => $issues === [], 'issues' => $issues, 'closed_history' => $history,
            'evidence' => compact('splits', 'settlements', 'adjustments', 'payments', 'paymentLinks', 'zeroProofs')];
    }
}
