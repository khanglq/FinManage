<?php

namespace Tests\Unit\Finance;

use App\Services\Finance\CurrencyAllocation;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CurrencyAllocationTest extends TestCase
{
    public function test_largest_remainder_uses_stable_ids_and_is_symmetric(): void
    {
        $allocator = new CurrencyAllocation();
        $this->assertSame([11 => '1.000', 22 => '1.000', 33 => '0.000'],
            $allocator->allocate([33 => '0.01', 11 => '0.01', 22 => '0.01'], '50', 'VND'));
        $this->assertSame([11 => '-1.000', 22 => '-1.000', 33 => '0.000'],
            $allocator->allocate([22 => '-0.01', 33 => '-0.01', 11 => '-0.01'], '50', 'VND'));
        $this->assertSame([4 => '0.010', 5 => '0.000', 6 => '0.000'],
            $allocator->allocate([5 => '0.002', 6 => '0.001', 4 => '0.003'], '1', 'USD'));
    }

    public function test_zero_and_different_remainders_preserve_rounded_total(): void
    {
        $allocator = new CurrencyAllocation();
        $this->assertSame([1 => '2.000', 2 => '1.000', 3 => '0.000'],
            $allocator->allocate([1 => '0.03', 2 => '0.02', 3 => '0'], '50', 'VND'));
        $this->assertSame([4 => '0.000'], $allocator->allocate([4 => '0'], '1', 'USD'));
    }

    public function test_varied_allocations_preserve_the_converted_total_and_input_order_does_not_matter(): void
    {
        $allocator = new CurrencyAllocation();
        $math = app(\App\Services\Finance\CurrencyConversionMath::class);
        for ($case = 1; $case <= 60; $case++) {
            $rows = [];
            $source = \Brick\Math\BigDecimal::zero();
            for ($id = 1; $id <= 2 + $case % 5; $id++) {
                $amount = sprintf('0.%03d', ($case * 37 + $id * 53) % 1000);
                $rows[$id] = $amount;
                $source = $source->plus($amount);
            }
            $currency = $case % 2 ? 'VND' : 'USD';
            $rate = $case % 2 ? '50' : '0.37';
            $actual = $allocator->allocate($rows, $rate, $currency);
            $reversed = $allocator->allocate(array_reverse($rows, true), $rate, $currency);
            $sum = array_reduce($actual, fn ($total, $value) => $total->plus($value), \Brick\Math\BigDecimal::zero());
            $this->assertTrue($sum->isEqualTo($math->convert((string) $source, $rate, $currency)));
            $this->assertSame($actual, $reversed);
        }
    }

    public function test_invalid_ids_mixed_signs_or_unsupported_values_are_rejected(): void
    {
        $allocator = new CurrencyAllocation();
        foreach ([[[0 => '1'], '1', 'VND'], [[1 => '1', 2 => '-1'], '1', 'VND'],
            [[1 => 'x'], '1', 'USD'], [[1 => '1'], '0', 'USD'], [[1 => '1'], '1', 'EUR']] as [$rows, $rate, $currency]) {
            try {
                $allocator->allocate($rows, $rate, $currency);
                $this->fail('Invalid allocation accepted.');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }
}
