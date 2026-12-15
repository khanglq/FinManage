<?php

namespace App\Services\Finance;

use App\Models\Transaction;

class TransactionCurrencyReader
{
    public function historical(Transaction $transaction): string
    {
        return strtoupper(trim((string) $transaction->currency_snapshot)) ?: 'UNKNOWN';
    }

    public function resolve(Transaction $transaction): ?string
    {
        $currency = strtoupper(trim((string) $transaction->currency_snapshot));

        return $currency === '' || $currency === 'UNKNOWN' ? null : $currency;
    }
}
