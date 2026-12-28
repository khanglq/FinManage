<?php

namespace App\Services\Finance;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

/** Exact currency conversion; the rate represents NEW units for one OLD unit. */
final class CurrencyConversionMath
{
    public function convert(string $amount, string $rate, string $targetCurrency): string
    {
        if (! preg_match('/^([0-9]+)(?:\.([0-9]+))?$/D', $rate, $parts)
            || strlen($parts[1] ?? '') > 18 || strlen($parts[2] ?? '') > 18
            || BigDecimal::of($rate)->isLessThanOrEqualTo(0)) {
            throw ValidationException::withMessages(['rate' => __('lang.currency_conversion_rate_invalid')]);
        }
        $scale = CurrencyCatalog::SCALES[$targetCurrency] ?? null;
        if ($scale === null) {
            throw ValidationException::withMessages(['currency' => __('lang.currency_conversion_target_invalid')]);
        }
        if (! preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D', $amount)) {
            throw ValidationException::withMessages(['amount' => __('lang.currency_conversion_amount_invalid')]);
        }
        $result = BigDecimal::of($amount)->multipliedBy($rate)->toScale($scale, RoundingMode::HalfUp);
        if ($result->abs()->isGreaterThan('999999999999999.999')) {
            throw ValidationException::withMessages(['amount' => __('lang.currency_conversion_overflow')]);
        }

        return (string) $result->toScale(3);
    }
}
