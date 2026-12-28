<?php

namespace Tests\Support;

use App\Models\Account;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;

/** Build historical rows through model invariants, then restore the scope's legacy state. */
final class LegacyCurrencyFixture
{
    public static function account(array $attributes): Account
    {
        if (! isset($attributes['finance_scope_id'])) return Account::create($attributes);
        $currency = strtoupper((string) ($attributes['currency'] ?? 'VND'));

        return self::withCurrency((int) $attributes['finance_scope_id'], $currency, fn () => Account::create($attributes));
    }

    public static function transaction(array $attributes): Transaction
    {
        if (! isset($attributes['finance_scope_id'], $attributes['account_id'])) return Transaction::create($attributes);
        $currency = DB::table('accounts')->where('id', $attributes['account_id'])->value('currency') ?: 'VND';

        return self::withCurrency((int) $attributes['finance_scope_id'], (string) $currency, fn () => Transaction::create($attributes));
    }

    public static function budget(array $attributes): \App\Models\Budget
    {
        $currency = strtoupper((string) ($attributes['currency_snapshot'] ?? 'VND'));

        return self::withCurrency((int) $attributes['finance_scope_id'], $currency, fn () => \App\Models\Budget::create($attributes));
    }

    public static function recordForCurrency(?string $currency, array $attributes, array $dateResolutions = []): Transaction
    {
        return self::withCurrency((int) $attributes['finance_scope_id'], (string) $currency,
            fn () => Transaction::recordForCurrency($currency, $attributes, $dateResolutions));
    }

    public static function saveTransaction(Transaction $transaction): void
    {
        $currency = DB::table('accounts')->where('id', $transaction->account_id)->value('currency') ?: 'VND';
        self::withCurrency((int) $transaction->finance_scope_id, (string) $currency, fn () => $transaction->save());
    }

    private static function withCurrency(int $scopeId, string $currency, callable $write): mixed
    {
        $original = DB::table('finance_scopes')->where('id', $scopeId)->value('currency_code');
        if ($original !== null) {
            return $write();
        }
        DB::table('finance_scopes')->where('id', $scopeId)->update(['currency_code' => $currency]);
        try {
            return $write();
        } finally {
            DB::table('finance_scopes')->where('id', $scopeId)->update(['currency_code' => null]);
        }
    }
}
