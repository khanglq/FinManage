<?php

namespace App\Services\Finance;

use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;

/** Compute a new immutable basis after a scope change; callers must verify paid facts under scope locks. */
final class SettlementBasisRebase
{
    public function rebase(array $basis, string $sourcePaid, string $side, string $targetCurrency, string $rate): array
    {
        if (! in_array($side, ['team', 'personal'], true)
            || ! isset($basis['source_currency'], $basis['source_remaining'], $basis['team_currency'],
                $basis['team_remaining'], $basis['personal_currency'], $basis['personal_remaining'])
            || ! isset(CurrencyCatalog::SCALES[$basis['source_currency']], CurrencyCatalog::SCALES[$basis['team_currency']],
                CurrencyCatalog::SCALES[$basis['personal_currency']])
            || $targetCurrency === $basis[$side.'_currency']) {
            $this->invalid();
        }
        if (! is_string($basis['source_remaining'])) $this->invalid();
        foreach (['team_remaining', 'personal_remaining'] as $field) {
            if (! is_string($basis[$field]) || ! preg_match('/^[0-9]{1,36}(?:\.[0-9]{1,18})?$/D', $basis[$field])) {
                $this->invalid();
            }
        }
        $exact = app(ExactObligationAmount::class);
        $source = $exact->parse($basis['source_remaining']);
        $paid = $exact->parse($sourcePaid);
        if ($source->isZero() || $paid->isGreaterThan($source)) $this->invalid();
        $math = app(CurrencyConversionMath::class);
        $math->convert('0', $rate, $targetCurrency);
        $result = ['source_currency' => $basis['source_currency'],
            'source_remaining' => $exact->format($source->minus($paid))];
        foreach (['team', 'personal'] as $ledger) {
            $currency = $basis[$ledger.'_currency'];
            $balance = $basis[$ledger.'_remaining'];
            $normalized = $math->convert($balance, '1', $currency);
            if (! BigDecimal::of($balance)->isEqualTo($normalized)) $this->invalid();
            $remaining = $paid->isZero()
                ? $normalized
                : app(CumulativeSettlementAllocation::class)->allocate((string) $source, $normalized, '0', (string) $paid, $currency)['remaining'];
            $result[$ledger.'_currency'] = $ledger === $side ? $targetCurrency : $currency;
            $result[$ledger.'_remaining'] = $ledger === $side ? $math->convert($remaining, $rate, $targetCurrency) : $remaining;
        }

        return $result;
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['amount' => __('lang.currency_conversion_amount_invalid')]);
    }
}
