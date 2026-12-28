<?php

namespace App\Services\Finance;

use App\Models\Budget;
use App\Models\Transaction;
use App\Services\ApplicationSettings;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class BudgetProgress
{
    public function currencyForWrite(Budget $budget, ?string $requested, string|int|float|null $amount = null): ?string
    {
        $current = strtoupper(trim((string) $budget->currency_snapshot));
        $requested = strtoupper(trim((string) $requested));
        if ($current !== '' && $requested !== '' && $current !== $requested) {
            throw ValidationException::withMessages(['currency_snapshot' => __('lang.budget_currency_immutable')]);
        }

        $scopeCurrency = \App\Models\FinanceScope::query()->whereKey($budget->finance_scope_id)->value('currency_code');
        if ($scopeCurrency === null && (! $budget->exists || $budget->isDirty('amount'))) {
            throw ValidationException::withMessages(['currency_snapshot' => __('lang.scope_currency_unreconciled')]);
        }
        if ($scopeCurrency !== null && (($requested !== '' && $requested !== $scopeCurrency)
            || ($current !== '' && $current !== $scopeCurrency))) {
            throw ValidationException::withMessages(['currency_snapshot' => __('lang.budget_currency_immutable')]);
        }
        $currency = $current ?: ($requested ?: $scopeCurrency);
        if ($currency === null && ! $budget->exists) {
            $currency = strtoupper((string) (app(ApplicationSettings::class)->get()['currency'] ?? config('finmanage.currency', 'VND')));
        }
        if ($currency !== null && $amount !== null) {
            app(MoneyAmountPrecision::class)->assertAllowed($amount, $currency, 'amount');
        }

        return $currency;
    }

    /** @param Collection<int, Transaction> $transactions */
    public function calculate(Budget $budget, Collection $transactions): array
    {
        $currency = strtoupper(trim((string) $budget->currency_snapshot));
        $unavailable = ['currency' => $currency ?: null, 'used' => null, 'remaining' => null, 'progress_available' => false, 'progress_issue' => $currency ? null : 'budget_currency_missing'];
        if ($currency === '') return $unavailable;

        $used = BigDecimal::zero();
        foreach ($transactions as $transaction) {
            $transactionCurrency = strtoupper(trim((string) ($transaction->getAttributes()['currency_snapshot'] ?? '')));
            if ($transactionCurrency === '') return [...$unavailable, 'progress_issue' => 'missing_snapshot'];
            if ($transactionCurrency !== $currency) return [...$unavailable, 'progress_issue' => 'currency_mismatch'];
            $used = $used->plus((string) $transaction->getAttributes()['amount']);
        }
        $remaining = BigDecimal::of((string) $budget->amount)->minus($used);
        if ($remaining->isNegative()) $remaining = BigDecimal::zero();

        return ['currency' => $currency, 'used' => (string) $used->toScale(3), 'remaining' => (string) $remaining->toScale(3), 'progress_available' => true, 'progress_issue' => null];
    }
}
