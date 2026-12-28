<?php

namespace Tests\Unit\Finance;

use App\Services\Finance\CurrencyConversionMath;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CurrencyConversionMathTest extends TestCase
{
    public function test_exact_conversion_uses_new_units_per_old_and_target_scale(): void
    {
        $math = new CurrencyConversionMath();
        self::assertSame('278750.000', $math->convert('11.15', '25000', 'VND'));
        self::assertSame('0.010', $math->convert('250', '0.00002', 'USD'));
        self::assertSame('-0.010', $math->convert('-250', '0.00002', 'USD'));
        self::assertSame('0.000', $math->convert('0', '999999999999999999.999999999999999999', 'USD'));
        self::assertSame('0.010', $math->convert('1', '0.005', 'USD'));
        self::assertSame('-1.000', $math->convert('-1', '0.5', 'VND'));
    }

    public function test_invalid_rates_codes_and_overflow_are_rejected(): void
    {
        $math = new CurrencyConversionMath();
        foreach (['0', '-1', '1e5', '.5', '1.', '1000000000000000000', '0.1234567890123456789', ''] as $rate) {
            try {
                $math->convert('1', $rate, 'USD');
                self::fail('Invalid rate accepted: '.$rate);
            } catch (ValidationException $e) {
                self::assertArrayHasKey('rate', $e->errors());
            }
        }
        foreach ([['999999999999999.999', '2', 'USD'], ['1', '1', 'XYZ'], ['1e3', '1', 'VND']] as [$amount, $rate, $currency]) {
            try {
                $math->convert($amount, $rate, $currency);
                self::fail('Invalid conversion accepted.');
            } catch (ValidationException $e) {
                self::assertNotEmpty($e->errors());
            }
        }
    }
}
