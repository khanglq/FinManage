<?php

namespace App\Services\Scopes;

use App\Models\FinanceScope;
use App\Services\Finance\CurrencyConversionMath;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Converts an independent account/transaction ledger. Not enabled in production yet. */
final class StandaloneCurrencyChangeEngine implements CurrencyChangeEngine
{
    public function ready(): bool
    {
        return true;
    }

    public function apply(FinanceScope $scope, array $preview, int $runId): void
    {
        if (DB::transactionLevel() < 1) throw new LogicException('Currency conversion requires a transaction.');
        if (($preview['exceptions'] ?? []) !== []) {
            throw new LogicException('A blocked preview cannot be converted.');
        }
        $linked = DB::table('finance_operation_transactions')->whereIn('transaction_id',
            DB::table('transactions')->where('finance_scope_id', $scope->id)->select('id'))->exists();
        if ($linked) throw new LogicException('Linked financial operations require both ledgers.');
        foreach ($preview['counts'] as $table => $count) {
            if (! in_array($table, ['accounts', 'transactions', 'budgets', 'goals', 'goal_progress_history'], true) && $count !== 0) {
                throw new LogicException('Standalone conversion does not support additional monetary data.');
            }
        }
        $this->applyLedger($scope, $preview, $runId);
    }

    /** Caller must have checked every linked and scope-specific monetary row. */
    public function applyLedger(FinanceScope $scope, array $preview, int $runId, array $transactionOverrides = []): void
    {
        if (DB::transactionLevel() < 1 || ($preview['exceptions'] ?? []) !== []) {
            throw new LogicException('A valid fenced currency conversion is required.');
        }
        foreach (['accounts' => ['opening_balance', 'currency'], 'transactions' => ['amount', 'currency_snapshot'],
            'budgets' => ['amount', 'currency_snapshot']] as $table => [$money, $currency]) {
            $rows = app(CurrencyChangeRows::class)->query($scope, $table)->orderBy('id')->lockForUpdate()->get();
            foreach ($rows as $row) {
                if ($row->$currency !== $preview['from']) throw new ConflictHttpException(__('lang.scope_preview_changed'));
                $before = [$money => (string) $row->$money, $currency => $row->$currency];
                $override = $table === 'transactions' ? ($transactionOverrides[(int) $row->id] ?? null) : null;
                if ($override !== null) {
                    if (! is_string($override) || ! preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $override)
                        || ! BigDecimal::of($override)->isEqualTo(
                        app(CurrencyConversionMath::class)->convert($override, '1', $preview['to']))) {
                        throw new ConflictHttpException(__('lang.scope_preview_changed'));
                    }
                    unset($transactionOverrides[(int) $row->id]);
                }
                $after = [$money => $override ?? app(CurrencyConversionMath::class)->convert((string) $row->$money, $preview['rate'], $preview['to']),
                    $currency => $preview['to']];
                $updated = DB::table($table)->where('id', $row->id)->where('finance_scope_id', $scope->id)
                    ->where($money, $row->$money)->where($currency, $row->$currency)->update($after);
                if ($updated !== 1) throw new ConflictHttpException(__('lang.scope_preview_changed'));
                $this->record($scope, $runId, $table, (int) $row->id, $before, $after);
            }
        }
        if ($transactionOverrides !== []) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        $historyTotals = [];
        $histories = app(CurrencyChangeRows::class)->query($scope, 'goal_progress_history')->orderBy('id')->lockForUpdate()->get();
        foreach ($histories as $row) {
            $before = ['amount' => (string) $row->amount];
            $after = ['amount' => app(CurrencyConversionMath::class)->convert((string) $row->amount, $preview['rate'], $preview['to'])];
            if (! BigDecimal::of($before['amount'])->isEqualTo($after['amount'])) {
                $updated = DB::table('goal_progress_history')->where('id', $row->id)->where('goal_id', $row->goal_id)
                    ->where('amount', $row->amount)->update($after);
                if ($updated !== 1) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $historyTotals[$row->goal_id] = ($historyTotals[$row->goal_id] ?? BigDecimal::zero())->plus($after['amount']);
            $this->record($scope, $runId, 'goal_progress_history', (int) $row->id, $before, $after);
        }
        $legacyByGoal = collect($preview['goal_legacy'])->keyBy('goal_id');
        foreach (app(CurrencyChangeRows::class)->query($scope, 'goals')->orderBy('id')->lockForUpdate()->get() as $goal) {
            $legacy = $legacyByGoal->get((int) $goal->id);
            if (! $legacy) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            $convertedLegacy = app(CurrencyConversionMath::class)->convert($legacy['legacy_amount'], $preview['rate'], $preview['to']);
            $deposit = ($historyTotals[$goal->id] ?? BigDecimal::zero())->plus($convertedLegacy);
            $before = ['opening_amount' => (string) $goal->opening_amount, 'target_amount' => (string) $goal->target_amount,
                'deposit_amount' => (string) $goal->deposit_amount];
            $after = ['opening_amount' => app(CurrencyConversionMath::class)->convert((string) $goal->opening_amount, $preview['rate'], $preview['to']),
                'target_amount' => app(CurrencyConversionMath::class)->convert((string) $goal->target_amount, $preview['rate'], $preview['to']),
                'deposit_amount' => app(CurrencyConversionMath::class)->convert((string) $deposit, '1', $preview['to'])];
            $changed = collect($before)->contains(fn ($value, $key): bool => ! BigDecimal::of($value)->isEqualTo($after[$key]));
            if ($changed) {
                $updated = DB::table('goals')->where('id', $goal->id)->where('finance_scope_id', $scope->id)
                    ->where('opening_amount', $goal->opening_amount)->where('target_amount', $goal->target_amount)
                    ->where('deposit_amount', $goal->deposit_amount)->update($after);
                if ($updated !== 1) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $auditBefore = [...$before, 'legacy_amount' => $legacy['legacy_amount'], 'legacy_evidence' => $legacy['proof']];
            $this->record($scope, $runId, 'goals', (int) $goal->id, $auditBefore, $after);
        }
    }

    private function record(FinanceScope $scope, int $runId, string $table, int $id, array $before, array $after): void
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
