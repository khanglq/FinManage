<?php

namespace Tests\Unit\Finance;

use App\Services\Finance\RecordedSettlementRebase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RecordedSettlementRebaseTest extends TestCase
{
    public function test_only_confirmed_allocations_reduce_the_basis_before_conversion(): void
    {
        $basis = ['source_currency' => 'USD', 'source_remaining' => '6',
            'team_currency' => 'VND', 'team_remaining' => '150000',
            'personal_currency' => 'USD', 'personal_remaining' => '6'];
        $payments = [
            ['id' => 1, 'status' => 'confirmed', 'source_paid_before' => '0', 'source_paid_after' => '2',
                'team_amount' => '50000', 'personal_amount' => '2'],
            ['id' => 2, 'status' => 'pending_confirmation', 'source_paid_before' => '2', 'source_paid_after' => '3',
                'team_amount' => '25000', 'personal_amount' => '1'],
            ['id' => 3, 'status' => 'rejected', 'source_paid_before' => '3', 'source_paid_after' => '4',
                'team_amount' => '25000', 'personal_amount' => '1'],
        ];
        $result = app(RecordedSettlementRebase::class)->rebase($basis, $payments, 'team', 'USD', '0.00004');
        $this->assertSame('4.000000000000000000', $result['source_remaining']);
        $this->assertSame('4.000', $result['team_remaining']);
        $this->assertSame('4.000', $result['personal_remaining']);
        $this->assertSame('USD', $result['team_currency']);
        $this->assertSame([1, 2, 3], array_column($result['source_evidence']['payments'], 'id'));
    }

    public function test_out_of_order_confirmation_preserves_recorded_rounding(): void
    {
        $basis = ['source_currency' => 'USD', 'source_remaining' => '3',
            'team_currency' => 'VND', 'team_remaining' => '2',
            'personal_currency' => 'USD', 'personal_remaining' => '3'];
        $payments = [
            ['id' => 1, 'status' => 'pending_confirmation', 'source_paid_before' => '0', 'source_paid_after' => '1',
                'team_amount' => '1', 'personal_amount' => '1'],
            ['id' => 2, 'status' => 'confirmed', 'source_paid_before' => '1', 'source_paid_after' => '2',
                'team_amount' => '0', 'personal_amount' => '1'],
        ];
        $result = app(RecordedSettlementRebase::class)->rebase($basis, $payments, 'team', 'USD', '1');
        $this->assertSame('2.000000000000000000', $result['source_remaining']);
        $this->assertSame('2.000', $result['team_remaining']);
        $this->assertSame('2.000', $result['personal_remaining']);
    }

    public function test_carried_pending_allocation_preserves_original_rounding_and_requires_matching_evidence(): void
    {
        $basis = ['source_currency' => 'USD', 'source_remaining' => '2',
            'team_currency' => 'VND', 'team_remaining' => '1',
            'personal_currency' => 'VND', 'personal_remaining' => '50000'];
        $payments = [['id' => 5, 'status' => 'pending_confirmation', 'source_paid_before' => '0',
            'source_paid_after' => '1', 'team_amount' => '0', 'personal_amount' => '25000']];
        $carry = [5 => ['payment_id' => 5, 'source_paid_before' => '0', 'source_paid_after' => '1',
            'team_amount' => '0', 'personal_amount' => '25000']];
        $service = app(RecordedSettlementRebase::class);
        $result = $service->rebase($basis, $payments, 'personal', 'USD', '0.00004', $carry);
        $this->assertSame('2.000000000000000000', $result['source_remaining']);
        $this->assertSame('1.000', $result['team_remaining']);
        $this->assertSame('2.000', $result['personal_remaining']);
        $carry[5]['team_amount'] = '1';
        try {
            $service->rebase($basis, $payments, 'personal', 'USD', '0.00004', $carry);
            $this->fail('Changed carry evidence must be rejected.');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }
    }

    public function test_overlapping_live_allocations_are_rejected(): void
    {
        $basis = ['source_currency' => 'USD', 'source_remaining' => '3',
            'team_currency' => 'VND', 'team_remaining' => '3',
            'personal_currency' => 'USD', 'personal_remaining' => '3'];
        $payments = [
            ['id' => 1, 'status' => 'confirmed', 'source_paid_before' => '0', 'source_paid_after' => '1',
                'team_amount' => '1', 'personal_amount' => '1'],
            ['id' => 2, 'status' => 'pending_confirmation', 'source_paid_before' => '0', 'source_paid_after' => '1',
                'team_amount' => '1', 'personal_amount' => '1'],
        ];
        $this->expectException(ValidationException::class);
        app(RecordedSettlementRebase::class)->rebase($basis, $payments, 'team', 'USD', '1');
    }

    public function test_overpaid_or_malformed_recorded_allocations_are_refused(): void
    {
        $basis = ['source_currency' => 'USD', 'source_remaining' => '1',
            'team_currency' => 'VND', 'team_remaining' => '3',
            'personal_currency' => 'USD', 'personal_remaining' => '1'];
        $invalid = [
            [['id' => 1, 'status' => 'confirmed', 'source_paid_before' => '0', 'source_paid_after' => '2', 'team_amount' => '3', 'personal_amount' => '1']],
            [['id' => 1, 'status' => 'confirmed', 'source_paid_before' => '0', 'source_paid_after' => '1/2', 'team_amount' => '4', 'personal_amount' => '0.5']],
            [['id' => 1, 'status' => 'other', 'source_paid_before' => '0', 'source_paid_after' => '1', 'team_amount' => '3', 'personal_amount' => '1']],
        ];
        foreach ($invalid as $payments) {
            try {
                app(RecordedSettlementRebase::class)->rebase($basis, $payments, 'team', 'USD', '0.00004');
                $this->fail('Invalid recorded allocation accepted.');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }
}
