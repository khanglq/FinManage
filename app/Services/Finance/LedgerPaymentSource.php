<?php

namespace App\Services\Finance;

use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;

/** Derive a payment in the obligation basis from the ledger used for entry. */
final class LedgerPaymentSource
{
    public function sourcePayment(string $sourceRemaining, string $ledgerRemaining, string $ledgerPayment, string $currency): string
    {
        if (! preg_match('/^[0-9]{1,36}(?:\.[0-9]{1,18})?$/D', $ledgerRemaining)
            || ! preg_match('/^[0-9]{1,36}(?:\.[0-9]{1,18})?$/D', $ledgerPayment)) {
            $this->invalid();
        }
        $exact = app(ExactObligationAmount::class);
        $source = $exact->parse($sourceRemaining);
        $balance = BigDecimal::of($ledgerRemaining);
        $payment = BigDecimal::of($ledgerPayment);
        $math = app(CurrencyConversionMath::class);
        $normalizedBalance = $math->convert($ledgerRemaining, '1', $currency);
        $normalizedPayment = $math->convert($ledgerPayment, '1', $currency);
        if ($source->isZero() || $balance->isZero() || $payment->isZero() || $payment->isGreaterThan($balance)
            || ! $balance->isEqualTo($normalizedBalance) || ! $payment->isEqualTo($normalizedPayment)) {
            $this->invalid();
        }

        return $exact->format($source->multipliedBy((string) $payment)->dividedBy((string) $balance));
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['amount' => __('lang.currency_conversion_amount_invalid')]);
    }
}
