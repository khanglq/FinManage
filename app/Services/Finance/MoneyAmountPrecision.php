<?php

namespace App\Services\Finance;

use App\Models\Account;
use App\Models\Transaction;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\RoundingNecessaryException;
use Illuminate\Validation\ValidationException;

final class MoneyAmountPrecision
{
    public function assertCompatibleAccount(?Transaction $transaction, Account $account): void
    {
        if (! $transaction || (int) $transaction->account_id === (int) $account->id) {
            return;
        }
        $previousCurrency = app(TransactionCurrencyReader::class)->resolve($transaction);
        $nextCurrency = $account->currency ?: (string) config('finmanage.currency', 'VND');
        if (! $previousCurrency || strtoupper($previousCurrency) !== strtoupper($nextCurrency)) {
            throw ValidationException::withMessages(['account_id' => __('lang.transaction_currency_mismatch')]);
        }
    }

    public function assertAllowed(string|int|float $amount, ?string $currency, string $field = 'amount'): void
    {
        $currency = strtoupper($currency ?: (string) config('finmanage.currency', 'VND'));
        $scale = match ($currency) {
            'VND' => 0,
            'USD' => 2,
            default => null,
        };
        if ($scale === null) {
            throw ValidationException::withMessages([$field => __('lang.unsupported_money_currency', ['currency' => $currency])]);
        }
        try {
            BigDecimal::of((string) $amount)->toScale($scale);
        } catch (RoundingNecessaryException) {
            throw ValidationException::withMessages([$field => __('lang.money_precision_invalid', ['currency' => $currency, 'digits' => $scale])]);
        }
    }
}
