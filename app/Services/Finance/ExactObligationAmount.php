<?php

namespace App\Services\Finance;

use Brick\Math\BigRational;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

/** Non-negative exact amounts for the obligation basis, including non-terminating fractions. */
final class ExactObligationAmount
{
    public function parse(string $value): BigRational
    {
        if (strlen($value) > 2048 || ! preg_match('/^(?:[0-9]{1,36}(?:\.[0-9]{1,18})?|[0-9]{1,1024}\/[1-9][0-9]{0,1023})$/D', $value)) {
            $this->invalid();
        }
        try {
            return BigRational::of($value);
        } catch (MathException) {
            $this->invalid();
        }
    }

    public function format(BigRational $value): string
    {
        if ($value->isNegative()) $this->invalid();
        try {
            $result = (string) $value->toScale(18, RoundingMode::Unnecessary);
        } catch (MathException) {
            $result = (string) $value;
        }
        if (! preg_match('/^[0-9]{1,36}(?:\.[0-9]{1,18})?$/D', $result)) {
            $result = $value->getNumerator().'/'.$value->getDenominator();
        }
        $this->parse($result);

        return $result;
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['amount' => __('lang.currency_conversion_amount_invalid')]);
    }
}
