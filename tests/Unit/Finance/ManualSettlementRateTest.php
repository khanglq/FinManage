<?php

namespace Tests\Unit\Finance;

use App\Services\Finance\ManualSettlementRate;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ManualSettlementRateTest extends TestCase
{
    public function test_manual_rate_preserves_the_team_amount_and_rounds_the_personal_leg(): void
    {
        $calculator = app(ManualSettlementRate::class);
        $this->assertSame('10.000', $calculator->personalAmount('250000', '25000', 'USD'));
        $this->assertSame('0.010', $calculator->personalAmount('125', '25000', 'USD'));
        $this->assertSame('25000.000', $calculator->personalAmount('1', '0.00004', 'VND'));
    }

    public function test_invalid_rate_and_zero_personal_payment_are_rejected(): void
    {
        $calculator = app(ManualSettlementRate::class);
        foreach (['0', '-1', 'abc', '1e9', '100000000000000000000'] as $rate) {
            try {
                $calculator->personalAmount('1', $rate, 'USD');
                $this->fail('An invalid rate must be rejected.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('rate', $error->errors());
            }
        }
        $this->expectException(ValidationException::class);
        $calculator->personalAmount('1', '25000', 'USD');
    }
}
