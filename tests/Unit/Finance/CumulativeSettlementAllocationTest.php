<?php

namespace Tests\Unit\Finance;

use App\Services\Finance\CumulativeSettlementAllocation;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CumulativeSettlementAllocationTest extends TestCase
{
    public function test_partial_payments_follow_the_fixed_basis_and_finish_without_residue(): void
    {
        $service = new CumulativeSettlementAllocation();
        $first = $service->allocate('6', '150000', '0', '2', 'VND');
        $this->assertSame(['payment' => '50000.000', 'remaining' => '100000.000'], $first);
        $second = $service->allocate('6', '150000', '2', '4', 'VND');
        $this->assertSame(['payment' => '100000.000', 'remaining' => '0.000'], $second);
        $this->assertSame(['payment' => '2.000', 'remaining' => '4.000'], $service->allocate('6', '6', '0', '2', 'USD'));
        $this->assertSame(['payment' => '4.000', 'remaining' => '0.000'], $service->allocate('6', '6', '2', '4', 'USD'));
    }

    public function test_rounding_zero_keeps_the_unpaid_source_and_the_last_payment_gets_remainder(): void
    {
        $service = new CumulativeSettlementAllocation();
        $this->assertSame(['payment' => '1.000', 'remaining' => '1.000'], $service->allocate('0.03', '2', '0', '0.01', 'VND'));
        $this->assertSame(['payment' => '0.000', 'remaining' => '1.000'], $service->allocate('0.03', '2', '0.01', '0.01', 'VND'));
        $this->assertSame(['payment' => '1.000', 'remaining' => '0.000'], $service->allocate('0.03', '2', '0.02', '0.01', 'VND'));
        $this->assertSame(['payment' => '0.000', 'remaining' => '0.000'], $service->allocate('0.01', '0', '0', '0.01', 'VND'));
    }

    public function test_nonterminating_source_fraction_is_preserved_exactly(): void
    {
        $service = new CumulativeSettlementAllocation();
        $this->assertSame(['payment' => '1.000', 'remaining' => '2.000'], $service->allocate('1', '3', '0', '1/3', 'VND'));
        $this->assertSame(['payment' => '1.000', 'remaining' => '1.000'], $service->allocate('1', '3', '1/3', '1/3', 'VND'));
        $this->assertSame(['payment' => '1.000', 'remaining' => '0.000'], $service->allocate('1', '3', '2/3', '1/3', 'VND'));
    }

    public function test_invalid_or_overpaid_inputs_are_rejected(): void
    {
        $service = new CumulativeSettlementAllocation();
        foreach ([['0', '0', '0', '1'], ['6', '100', '5', '2'], ['6', '-1', '0', '1'],
            ['6', '100', '-1', '1'], ['6', '100', '0', '0'], ['1/0', '3', '0', '1'],
            ['1', '3', '0', '1/-3'], ['1', '3', '0', str_repeat('1', 1025).'/3']] as [$basis, $target, $paid, $payment]) {
            try {
                $service->allocate($basis, $target, $paid, $payment, 'VND');
                $this->fail('Invalid allocation must be rejected.');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }
}
