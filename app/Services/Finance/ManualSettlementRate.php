<?php

namespace App\Services\Finance;

use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

/** Rate is Team currency units per one Personal currency unit. */
final class ManualSettlementRate
{
    public function personalAmount(string $teamAmount, string $rate, string $personalCurrency): string
    {
        app(CurrencyConversionMath::class)->convert('0', $rate, $personalCurrency);
        if (! preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $teamAmount) || BigDecimal::of($teamAmount)->isLessThanOrEqualTo(0)) {
            throw ValidationException::withMessages(['amount' => __('lang.currency_conversion_amount_invalid')]);
        }
        $scale = CurrencyCatalog::SCALES[$personalCurrency];
        $result = BigRational::of($teamAmount)->dividedBy($rate)->toScale($scale, RoundingMode::HalfUp);
        if ($result->isZero() || $result->isGreaterThan('999999999999999.999')) {
            throw ValidationException::withMessages(['amount' => __('lang.currency_conversion_amount_invalid')]);
        }

        return (string) $result->toScale(3);
    }
}
