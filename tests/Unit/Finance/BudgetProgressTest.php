<?php

namespace Tests\Unit\Finance;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Transaction;
use App\Services\Finance\BudgetProgress;
use Illuminate\Support\Collection;
use Tests\TestCase;

class BudgetProgressTest extends TestCase
{
    public function test_sums_decimal_amounts_without_floating_point_loss(): void
    {
        $budget = new Budget(['amount' => '700000000000.000']);
        $budget->setAttribute('currency_snapshot', 'VND');
        $items = new Collection();
        for ($i = 0; $i < 61; $i++) $items->push($this->transaction('10000000000.001', 'VND'));
        $result = app(BudgetProgress::class)->calculate($budget, $items);
        $this->assertSame('610000000000.061', $result['used']);
        $this->assertSame('89999999999.939', $result['remaining']);
        $this->assertTrue($result['progress_available']);
    }

    public function test_unknown_or_different_currencies_never_produce_an_aggregate(): void
    {
        $budget = new Budget(['amount' => '500']);
        $budget->setAttribute('currency_snapshot', 'VND');
        foreach ([[$this->transaction('100', 'USD')], [$this->transaction('100', null)]] as $items) {
            $result = app(BudgetProgress::class)->calculate($budget, new Collection($items));
            $this->assertNull($result['used']);
            $this->assertNull($result['remaining']);
            $this->assertFalse($result['progress_available']);
        }
        $legacy = $this->transaction('100', 'VND');
        $legacy->setAttribute('currency_snapshot', null);
        $result = app(BudgetProgress::class)->calculate($budget, new Collection([$legacy]));
        $this->assertFalse($result['progress_available']);
        $this->assertSame('missing_snapshot', $result['progress_issue']);
        $budget->setAttribute('currency_snapshot', null);
        $this->assertFalse(app(BudgetProgress::class)->calculate($budget, new Collection())['progress_available']);
    }

    private function transaction(string $amount, ?string $currency): Transaction
    {
        $transaction = new Transaction(['amount' => $amount]);
        $transaction->setAttribute('currency_snapshot', $currency);
        $transaction->setRelation('account', new Account(['currency' => $currency]));
        return $transaction;
    }
}
