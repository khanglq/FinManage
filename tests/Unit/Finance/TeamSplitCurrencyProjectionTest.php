<?php

namespace Tests\Unit\Finance;

use App\Services\Finance\TeamSplitCurrencyProjection;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TeamSplitCurrencyProjectionTest extends TestCase
{
    public function test_allocates_current_split_group_without_counting_waived_or_voided_as_due(): void
    {
        $rows = [
            ['id' => 3, 'transaction_id' => 12, 'settlement_id' => null, 'amount' => '0.01', 'status' => 'waived'],
            ['id' => 2, 'transaction_id' => 12, 'settlement_id' => 9, 'amount' => '0.01', 'status' => 'included'],
            ['id' => 1, 'transaction_id' => 12, 'settlement_id' => 8, 'amount' => '0.01', 'status' => 'included'],
            ['id' => 4, 'transaction_id' => 12, 'settlement_id' => null, 'amount' => '0.01', 'status' => 'voided'],
        ];
        $projection = app(TeamSplitCurrencyProjection::class)->project($rows, '50', 'VND');
        $this->assertSame([1 => '1.000', 2 => '1.000', 3 => '0.000', 4 => '1.000'], $projection['split_amounts']);
        $this->assertSame([8 => '1.000', 9 => '1.000'], $projection['settlement_due']);
        $this->assertSame($projection, app(TeamSplitCurrencyProjection::class)->project(array_reverse($rows), '50', 'VND'));
    }

    public function test_pending_does_not_count_as_settlement_and_signed_adjustments_remain_signed(): void
    {
        $result = app(TeamSplitCurrencyProjection::class)->project([
            ['id' => 7, 'transaction_id' => 13, 'settlement_id' => null, 'amount' => '0.01', 'status' => 'pending'],
            ['id' => 8, 'transaction_id' => 13, 'settlement_id' => 6, 'amount' => '0.02', 'status' => 'included'],
        ], '40', 'VND', [
            ['id' => 10, 'settlement_id' => 6, 'amount' => '-0.02'],
            ['id' => 11, 'settlement_id' => 6, 'amount' => '0.02'],
        ]);
        $this->assertSame([7 => '0.000', 8 => '1.000'], $result['split_amounts']);
        $this->assertSame([6 => '1.000'], $result['settlement_due']);
        $this->assertSame([10 => '-1.000', 11 => '1.000'], $result['adjustment_amounts']);
        $this->assertSame([6 => '1.000'], $result['settlement_effective_due']);
    }

    public function test_a_previously_rounded_zero_split_can_be_converted_again(): void
    {
        $result = app(TeamSplitCurrencyProjection::class)->project([
            ['id' => 1, 'transaction_id' => 2, 'settlement_id' => 4, 'amount' => '0.000', 'status' => 'included'],
            ['id' => 2, 'transaction_id' => 2, 'settlement_id' => 5, 'amount' => '1.000', 'status' => 'included'],
        ], '0.00004', 'USD');

        $this->assertSame([1 => '0.000', 2 => '0.000'], $result['split_amounts']);
        $this->assertSame([4 => '0.000', 5 => '0.000'], $result['settlement_due']);
    }

    public function test_refuses_invalid_status_or_missing_settlement_for_included_split(): void
    {
        foreach ([
            ['id' => 1, 'transaction_id' => 2, 'settlement_id' => null, 'amount' => '1', 'status' => 'included'],
            ['id' => 1, 'transaction_id' => 2, 'settlement_id' => null, 'amount' => '1', 'status' => 'unknown'],
        ] as $row) {
            try {
                app(TeamSplitCurrencyProjection::class)->project([$row], '1', 'USD');
                $this->fail('Invalid split accepted.');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }
}
