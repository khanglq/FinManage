<?php

namespace Tests\Unit\Finance;

use App\Services\Finance\SettlementBasisRebase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SettlementBasisRebaseTest extends TestCase
{
    public function test_rebases_remaining_ledgers_without_changing_the_other_currency(): void
    {
        $basis = ['source_currency' => 'USD', 'source_remaining' => '6',
            'team_currency' => 'VND', 'team_remaining' => '150000',
            'personal_currency' => 'USD', 'personal_remaining' => '6'];
        $service = new SettlementBasisRebase();
        $next = $service->rebase($basis, '2', 'team', 'USD', '0.00004');
        $this->assertSame([
            'source_currency' => 'USD', 'source_remaining' => '4.000000000000000000',
            'team_currency' => 'USD', 'team_remaining' => '4.000',
            'personal_currency' => 'USD', 'personal_remaining' => '4.000',
        ], $next);
        $this->assertSame([
            'source_currency' => 'USD', 'source_remaining' => '3.000000000000000000',
            'team_currency' => 'USD', 'team_remaining' => '3.000',
            'personal_currency' => 'VND', 'personal_remaining' => '75000.000',
        ], $service->rebase($next, '1', 'personal', 'VND', '25000'));
    }

    public function test_zero_rounded_ledger_keeps_source_remaining_until_paid(): void
    {
        $basis = ['source_currency' => 'USD', 'source_remaining' => '0.02',
            'team_currency' => 'VND', 'team_remaining' => '0',
            'personal_currency' => 'USD', 'personal_remaining' => '0.02'];
        $result = (new SettlementBasisRebase())->rebase($basis, '0.01', 'team', 'USD', '0.00004');
        $this->assertSame('0.010000000000000000', $result['source_remaining']);
        $this->assertSame('0.000', $result['team_remaining']);
        $this->assertSame('0.010', $result['personal_remaining']);
    }

    public function test_rebase_does_not_approximate_nonterminating_source_fraction(): void
    {
        $basis = ['source_currency' => 'USD', 'source_remaining' => '1',
            'team_currency' => 'VND', 'team_remaining' => '3',
            'personal_currency' => 'USD', 'personal_remaining' => '1'];
        $result = (new SettlementBasisRebase())->rebase($basis, '1/3', 'team', 'USD', '0.00004');
        $this->assertSame('2/3', $result['source_remaining']);
        $this->assertSame('0.000', $result['team_remaining']);
        $this->assertSame('0.670', $result['personal_remaining']);
    }

    public function test_rejects_invalid_paid_or_unchanged_target(): void
    {
        $basis = ['source_currency' => 'USD', 'source_remaining' => '6',
            'team_currency' => 'VND', 'team_remaining' => '150000',
            'personal_currency' => 'USD', 'personal_remaining' => '6'];
        foreach ([['7', 'team', 'USD'], ['-1', 'team', 'USD'], ['0', 'team', 'VND'], ['0', 'other', 'USD']] as [$paid, $side, $target]) {
            try {
                (new SettlementBasisRebase())->rebase($basis, $paid, $side, $target, '0.00004');
                $this->fail('Invalid rebase must be rejected.');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }
}
