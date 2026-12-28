<?php

namespace App\Services\Scopes;

use App\Models\Transaction;
use App\Services\Finance\CurrencyConversionMath;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Check each converted leg against its published conversion chain. */
final class ContributionCurrencyProof
{
    public function matches(Transaction $team, Transaction $personal): bool
    {
        $a = $this->origin($team);
        $b = $this->origin($personal);

        return $a !== null && $b !== null && $a['currency_snapshot'] === $b['currency_snapshot']
            && BigDecimal::of($a['amount'])->isEqualTo($b['amount']);
    }

    private function origin(Transaction $transaction): ?array
    {
        $current = ['amount' => (string) $transaction->amount, 'currency_snapshot' => (string) $transaction->currency_snapshot];
        $audits = DB::table('migration_items as item')->join('migration_runs as run', 'run.id', '=', 'item.migration_run_id')
            ->where('item.source_table', 'transactions')->where('item.target_table', 'transactions')
            ->where('item.source_key', (string) $transaction->id)->where('item.target_key', (string) $transaction->id)
            ->where('item.target_scope_key', (string) $transaction->finance_scope_id)
            ->where('run.scope_id', $transaction->finance_scope_id)->where('run.run_type', 'currency_change')
            ->where('run.status', 'published')->where('item.status', 'applied')
            ->orderByDesc('item.id')->lockForUpdate()
            ->get(['item.before_data', 'item.after_data', 'item.source_fingerprint', 'run.options']);
        try {
            foreach ($audits as $audit) {
                $before = json_decode((string) $audit->before_data, true, flags: JSON_THROW_ON_ERROR);
                $after = json_decode((string) $audit->after_data, true, flags: JSON_THROW_ON_ERROR);
                $options = json_decode((string) $audit->options, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($before) || ! is_array($after) || ! is_array($options)
                    || ! isset($before['amount'], $before['currency_snapshot'], $after['amount'], $after['currency_snapshot'],
                        $options['from'], $options['to'], $options['rate'])
                    || ! is_string($audit->source_fingerprint)
                    || ! hash_equals($audit->source_fingerprint, app(CurrencyAuditFingerprint::class)->for($before))
                    || $after['currency_snapshot'] !== $current['currency_snapshot']
                    || ! BigDecimal::of((string) $after['amount'])->isEqualTo($current['amount'])
                    || $options['from'] !== $before['currency_snapshot'] || $options['to'] !== $after['currency_snapshot']
                    || ! BigDecimal::of((string) $after['amount'])->isEqualTo(
                        app(CurrencyConversionMath::class)->convert((string) $before['amount'], (string) $options['rate'], $options['to'])
                    )) return null;
                $current = ['amount' => (string) $before['amount'], 'currency_snapshot' => $before['currency_snapshot']];
            }
        } catch (Throwable) {
            return null;
        }

        return $current;
    }
}
