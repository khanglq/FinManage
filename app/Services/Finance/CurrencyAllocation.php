<?php

namespace App\Services\Finance;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

/** Allocate a rounded total by largest remainder, breaking ties by stable row ID. */
final class CurrencyAllocation
{
    /** @param array<int|string, string> $amounts @return array<int|string, string> */
    public function allocate(array $amounts, string $rate, string $targetCurrency): array
    {
        app(CurrencyConversionMath::class)->convert('0', $rate, $targetCurrency);
        $scale = CurrencyCatalog::SCALES[$targetCurrency];
        $multiplier = $scale === 0 ? '1' : '100';
        $rows = [];
        $total = BigDecimal::zero();
        $sign = 0;
        foreach ($amounts as $id => $value) {
            if (! preg_match('/^[1-9][0-9]*$/D', (string) $id)
                || ! is_string($value) || ! preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D', $value)) {
                throw ValidationException::withMessages(['amount' => __('lang.currency_conversion_amount_invalid')]);
            }
            $amount = BigDecimal::of($value);
            $rowSign = $amount->isNegative() ? -1 : ($amount->isZero() ? 0 : 1);
            if ($rowSign !== 0 && $sign !== 0 && $rowSign !== $sign) {
                throw ValidationException::withMessages(['amount' => __('lang.currency_allocation_mixed_signs')]);
            }
            if ($rowSign !== 0) $sign = $rowSign;
            $total = $total->plus($amount->abs());
            $minor = $amount->abs()->multipliedBy($rate)->multipliedBy($multiplier);
            $floor = $minor->toScale(0, RoundingMode::Down);
            $rows[] = ['id' => $id, 'units' => $floor, 'remainder' => $minor->minus($floor)];
        }
        $converted = app(CurrencyConversionMath::class)->convert((string) $total, $rate, $targetCurrency);
        $target = BigDecimal::of($converted)->multipliedBy($multiplier)->toScale(0);
        $floors = BigDecimal::zero();
        foreach ($rows as $row) $floors = $floors->plus($row['units']);
        $remaining = $target->minus($floors)->toInt();
        if ($remaining < 0 || $remaining > count($rows)) throw new \LogicException('Invalid allocation remainder.');

        usort($rows, static function (array $left, array $right): int {
            $comparison = $right['remainder']->compareTo($left['remainder']);

            return $comparison ?: BigInteger::of((string) $left['id'])->compareTo((string) $right['id']);
        });
        foreach ($rows as $i => &$row) {
            if ($i < $remaining) $row['units'] = $row['units']->plus('1');
        }
        unset($row);
        usort($rows, static fn (array $a, array $b): int => BigInteger::of((string) $a['id'])->compareTo((string) $b['id']));
        $result = [];
        foreach ($rows as $row) {
            $amount = $row['units']->dividedBy($multiplier, $scale)->toScale(3);
            if ($sign < 0 && ! $amount->isZero()) $amount = $amount->negated();
            $result[$row['id']] = (string) $amount;
        }

        return $result;
    }
}
