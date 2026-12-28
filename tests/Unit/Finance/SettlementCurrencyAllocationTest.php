<?php

namespace Tests\Unit\Finance;

use App\Services\Finance\SettlementCurrencyAllocation;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SettlementCurrencyAllocationTest extends TestCase
{
    public function test_allocates_confirmed_payments_and_remaining_to_the_fixed_converted_due(): void
    {
        $result = app(SettlementCurrencyAllocation::class)->allocate('10.000', '250000.000', [
            ['id' => 2, 'amount' => '2.000', 'status' => 'rejected'],
            ['id' => 3, 'amount' => '1.000', 'status' => 'pending_confirmation'],
            ['id' => 1, 'amount' => '4.000', 'status' => 'confirmed'],
        ], 'VND');

        $this->assertSame([1 => '100000.000'], $result['payments']);
        $this->assertSame('150000.000', $result['remaining']);
        $this->assertSame('100000.000', $result['paid']);
    }

    public function test_closed_and_open_obligations_allocate_remainder_deterministically(): void
    {
        $service = app(SettlementCurrencyAllocation::class);
        $closed = $service->allocate('0.03', '2', [
            ['id' => 3, 'amount' => '0.01', 'status' => 'confirmed'],
            ['id' => 1, 'amount' => '0.01', 'status' => 'confirmed'],
            ['id' => 2, 'amount' => '0.01', 'status' => 'confirmed'],
        ], 'VND');
        $this->assertSame([1 => '1.000', 2 => '1.000', 3 => '0.000'], $closed['payments']);
        $this->assertSame('2.000', $closed['paid']);
        $this->assertSame('0.000', $closed['remaining']);

        $open = $service->allocate('0.03', '2', [
            ['id' => 1, 'amount' => '0.01', 'status' => 'confirmed'],
        ], 'VND');
        $this->assertSame([1 => '1.000'], $open['payments']);
        $this->assertSame('1.000', $open['remaining']);
    }

    public function test_refuses_overpayment_and_nonzero_target_when_source_is_zero(): void
    {
        $service = app(SettlementCurrencyAllocation::class);
        foreach ([
            ['1', '2', [['id' => 1, 'amount' => '2', 'status' => 'confirmed']]],
            ['0', '1', []],
        ] as [$source, $target, $payments]) {
            try {
                $service->allocate($source, $target, $payments, 'VND');
                $this->fail('Invalid allocation accepted.');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }
}
