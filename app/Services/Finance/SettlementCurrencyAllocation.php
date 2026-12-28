<?php

namespace App\Services\Finance;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

/** Allocate a fixed converted obligation across confirmed payments and its remainder. */
final class SettlementCurrencyAllocation
{
    public function allocate(string $sourceDue, string $targetDue, array $payments, string $currency, bool $allowVerifiedZero = false): array
    {
        $math = app(CurrencyConversionMath::class);
        if (! preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $sourceDue)
            || ! preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $targetDue)) {
            $this->invalid();
        }
        $source = BigDecimal::of($sourceDue);
        $target = BigDecimal::of($math->convert($targetDue, '1', $currency));
        if (! $target->isEqualTo($targetDue)) $this->invalid();

        $paid = BigDecimal::zero();
        $confirmed = [];
        $seen = [];
        foreach ($payments as $payment) {
            $id = $payment['id'] ?? null;
            $amount = $payment['amount'] ?? null;
            $status = $payment['status'] ?? null;
            if ((! is_int($id) && ! is_string($id)) || ! preg_match('/^[1-9][0-9]*$/D', (string) $id)
                || isset($seen[$id]) || ! is_string($amount)
                || ! preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $amount)
                || BigDecimal::of($amount)->isNegative()
                || (! $allowVerifiedZero && BigDecimal::of($amount)->isZero())
                || ! in_array($status, ['confirmed', 'rejected', 'pending_confirmation'], true)) {
                $this->invalid();
            }
            $seen[$id] = true;
            if ($status === 'confirmed') {
                $confirmed[$id] = BigDecimal::of($amount);
                $paid = $paid->plus($amount);
            }
        }
        if ($paid->isGreaterThan($source) || ($source->isZero() && ! $target->isZero())) $this->invalid();

        $scale = CurrencyCatalog::SCALES[$currency];
        $factor = $scale === 0 ? '1' : '100';
        $units = $target->multipliedBy($factor)->toScale(0);
        $rows = [];
        foreach ($confirmed as $id => $amount) $rows[] = ['id' => $id, 'amount' => $amount];
        $rows[] = ['id' => null, 'amount' => $source->minus($paid)];
        $floorTotal = BigDecimal::zero();
        foreach ($rows as &$row) {
            $exact = $source->isZero() ? BigRational::zero() : BigRational::of((string) $row['amount'])
                ->multipliedBy((string) $units)->dividedBy((string) $source);
            $row['units'] = $exact->toScale(0, RoundingMode::Down);
            $row['remainder'] = $exact->minus((string) $row['units']);
            $floorTotal = $floorTotal->plus($row['units']);
        }
        unset($row);
        $remainingUnits = $units->minus($floorTotal)->toInt();
        if ($remainingUnits < 0 || $remainingUnits > count($rows)) throw new \LogicException('Invalid payment allocation remainder.');
        usort($rows, static function (array $a, array $b): int {
            $byRemainder = $b['remainder']->compareTo($a['remainder']);
            if ($byRemainder !== 0) return $byRemainder;
            if ($a['id'] === null) return $b['id'] === null ? 0 : 1;
            if ($b['id'] === null) return -1;

            return BigInteger::of((string) $a['id'])->compareTo((string) $b['id']);
        });
        foreach ($rows as $index => &$row) {
            if ($index < $remainingUnits) $row['units'] = $row['units']->plus('1');
        }
        unset($row);

        $results = [];
        $newPaid = BigDecimal::zero();
        $remaining = '0.000';
        foreach ($rows as $row) {
            $value = $row['units']->dividedBy($factor, $scale)->toScale(3);
            if ($row['id'] === null) {
                $remaining = (string) $value;
            } else {
                $results[$row['id']] = (string) $value;
                $newPaid = $newPaid->plus($value);
            }
        }
        ksort($results, SORT_NUMERIC);

        return ['payments' => $results, 'paid' => (string) $newPaid->toScale(3), 'remaining' => $remaining];
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['amount' => __('lang.currency_conversion_amount_invalid')]);
    }
}
