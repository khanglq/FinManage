<?php

namespace Tests\Unit\Finance;

use App\Services\Finance\LedgerPaymentSource;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class LedgerPaymentSourceTest extends TestCase
{
    public function test_payment_from_either_ledger_maps_to_the_same_exact_obligation_basis(): void
    {
        $service = new LedgerPaymentSource();
        $this->assertSame('1/3', $service->sourcePayment('1', '3', '1', 'VND'));
        $this->assertSame('0.010000000000000000', $service->sourcePayment('1', '1', '0.01', 'USD'));
        $this->assertSame('2/3', $service->sourcePayment('1', '3', '2', 'VND'));
        $this->assertSame('1/3', $service->sourcePayment('2/3', '2', '1', 'VND'));
        $this->assertSame('1/3', $service->sourcePayment('1/3', '1', '1', 'VND'));
    }

    public function test_zero_balance_overpayment_and_wrong_precision_are_rejected(): void
    {
        $service = new LedgerPaymentSource();
        foreach ([['1', '0', '1', 'VND'], ['1', '3', '4', 'VND'],
            ['1', '3', '0.5', 'VND'], ['1', '3', '0', 'VND']] as [$source, $balance, $amount, $currency]) {
            try {
                $service->sourcePayment($source, $balance, $amount, $currency);
                $this->fail('Invalid source payment accepted.');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }
}
