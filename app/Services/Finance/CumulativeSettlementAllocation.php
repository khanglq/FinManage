<?php

namespace App\Services\Finance;

use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

/** Derive one payment from the cumulative proportion of an immutable obligation basis. */
final class CumulativeSettlementAllocation
{
    public function allocate(string $sourceBasis, string $targetBasis, string $sourcePaid, string $sourcePayment, string $currency): array
    {
        if (! preg_match('/^[0-9]{1,36}(?:\.[0-9]{1,18})?$/D', $targetBasis)) $this->invalid();
        $exact = app(ExactObligationAmount::class);
        $basis = $exact->parse($sourceBasis);
        $paid = $exact->parse($sourcePaid);
        $payment = $exact->parse($sourcePayment);
        $target = BigDecimal::of($targetBasis);
        $normalized = app(CurrencyConversionMath::class)->convert($targetBasis, '1', $currency);
        if ($basis->isZero() || $payment->isZero() || $paid->plus($payment)->isGreaterThan($basis)
            || ! $target->isEqualTo($normalized)) {
            $this->invalid();
        }

        $scale = CurrencyCatalog::SCALES[$currency];
        $calculate = static fn (BigRational $source): BigDecimal => BigRational::of((string) $target)
            ->multipliedBy((string) $source)->dividedBy((string) $basis)->toScale($scale, RoundingMode::HalfUp);
        $before = $calculate($paid);
        $after = $calculate($paid->plus($payment));

        return ['payment' => (string) $after->minus($before)->toScale(3),
            'remaining' => (string) $target->minus($after)->toScale(3)];
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['amount' => __('lang.currency_conversion_amount_invalid')]);
    }
}
