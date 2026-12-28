<?php

namespace App\Services\Finance;

use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;

/** Computes a deterministic preview; publishing and payment allocation are separate steps. */
final class TeamSplitCurrencyProjection
{
    public function project(array $splits, string $rate, string $currency, array $adjustments = [], array $closedHistory = []): array
    {
        $math = app(CurrencyConversionMath::class);
        $math->convert('0', $rate, $currency);
        $groups = [];
        $splitAmounts = [];
        $seen = [];

        foreach ($splits as $split) {
            $id = $split['id'] ?? null;
            $transaction = $split['transaction_id'] ?? null;
            $settlement = $split['settlement_id'] ?? null;
            $status = $split['status'] ?? null;
            $value = $split['amount'] ?? null;
            if (! $this->validId($id) || ! $this->validId($transaction) || isset($seen[$id])
                || ! is_string($value) || ! preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $value)
                || BigDecimal::of($value)->isLessThan(0)
                || ! in_array($status, ['pending', 'included', 'waived', 'voided', 'superseded'], true)
                || ($status === 'included' && ! $this->validId($settlement))
                || ($status !== 'included' && $settlement !== null)) {
                throw ValidationException::withMessages(['amount' => __('lang.currency_conversion_amount_invalid')]);
            }
            $seen[$id] = true;
            if (in_array($status, ['voided', 'superseded'], true)) {
                $splitAmounts[$id] = $math->convert($value, $rate, $currency);
            } else {
                $groups[$transaction][$id] = $value;
            }
        }

        foreach ($groups as $amounts) {
            $splitAmounts += app(CurrencyAllocation::class)->allocate($amounts, $rate, $currency);
        }
        ksort($splitAmounts, SORT_NUMERIC);
        $due = [];
        foreach ($splits as $split) {
            if ($split['status'] === 'included') {
                $id = $split['settlement_id'];
                $due[$id] = ($due[$id] ?? BigDecimal::zero())->plus($splitAmounts[$split['id']]);
            }
        }

        // Fully paid legacy rows can lack matching splits. Preserve the recorded total
        // instead of reconstructing it from incomplete detail or inventing a split.
        foreach ($closedHistory as $id => $storedDue) {
            $due[$id] = BigDecimal::of($math->convert($storedDue, $rate, $currency));
        }
        $adjustmentAmounts = [];
        $effective = $due;
        foreach ($adjustments as $adjustment) {
            $id = $adjustment['id'] ?? null;
            $settlement = $adjustment['settlement_id'] ?? null;
            $value = $adjustment['amount'] ?? null;
            if (! $this->validId($id) || ! $this->validId($settlement) || isset($adjustmentAmounts[$id])
                || ! isset($due[$settlement]) || ! is_string($value)) {
                throw ValidationException::withMessages(['amount' => __('lang.currency_conversion_amount_invalid')]);
            }
            $adjustmentAmounts[$id] = $math->convert($value, $rate, $currency);
            $effective[$settlement] = $effective[$settlement]->plus($adjustmentAmounts[$id]);
        }

        $format = fn (array $values): array => collect($values)
            ->sortKeys(SORT_NUMERIC)
            ->map(fn (BigDecimal $value): string => $math->convert((string) $value, '1', $currency))
            ->all();
        ksort($adjustmentAmounts, SORT_NUMERIC);

        return ['split_amounts' => $splitAmounts, 'settlement_due' => $format($due),
            'adjustment_amounts' => $adjustmentAmounts, 'settlement_effective_due' => $format($effective)];
    }

    private function validId(mixed $id): bool
    {
        return (is_int($id) || is_string($id)) && preg_match('/^[1-9][0-9]*$/D', (string) $id) === 1;
    }
}
