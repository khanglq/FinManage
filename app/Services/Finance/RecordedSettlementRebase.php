<?php

namespace App\Services\Finance;

use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Illuminate\Validation\ValidationException;

/** Internal projection; callers must reconcile and convert pending legs before publication. */
final class RecordedSettlementRebase
{
    public function rebase(array $basis, array $payments, string $side, string $targetCurrency, string $rate, array $verifiedCarry = []): array
    {
        if (! in_array($side, ['team', 'personal'], true)
            || ! isset($basis['source_currency'], $basis['source_remaining'], $basis['team_currency'],
                $basis['team_remaining'], $basis['personal_currency'], $basis['personal_remaining'])
            || ! isset(CurrencyCatalog::SCALES[$basis['source_currency']], CurrencyCatalog::SCALES[$basis['team_currency']],
                CurrencyCatalog::SCALES[$basis['personal_currency']])
            || $targetCurrency === $basis[$side.'_currency'] || ! is_string($basis['source_remaining'])) {
            $this->invalid();
        }
        $exact = app(ExactObligationAmount::class);
        $source = $exact->parse($basis['source_remaining']);
        if ($source->isZero()) $this->invalid();
        $math = app(CurrencyConversionMath::class);
        $math->convert('0', $rate, $targetCurrency);
        $balances = [];
        foreach (['team', 'personal'] as $ledger) {
            $value = $basis[$ledger.'_remaining'];
            if (! is_string($value) || ! preg_match('/^[0-9]{1,36}(?:\.[0-9]{1,18})?$/D', $value)) $this->invalid();
            $balances[$ledger] = BigDecimal::of($value);
            if (! $balances[$ledger]->isEqualTo($math->convert($value, '1', $basis[$ledger.'_currency']))) $this->invalid();
        }

        $seen = [];
        $live = [];
        $confirmedSource = BigRational::zero();
        $confirmed = ['team' => BigDecimal::zero(), 'personal' => BigDecimal::zero()];
        foreach ($payments as $payment) {
            $id = $payment['id'] ?? null;
            $status = $payment['status'] ?? null;
            if ((! is_int($id) && ! is_string($id)) || ! preg_match('/^[1-9][0-9]*$/D', (string) $id)
                || isset($seen[$id]) || ! in_array($status, ['confirmed', 'pending_confirmation', 'rejected'], true)
                || ! is_string($payment['source_paid_before'] ?? null) || ! is_string($payment['source_paid_after'] ?? null)) {
                $this->invalid();
            }
            $seen[$id] = true;
            $before = $exact->parse($payment['source_paid_before']);
            $after = $exact->parse($payment['source_paid_after']);
            if ($after->isLessThanOrEqualTo($before) || $after->isGreaterThan($source)) $this->invalid();
            $carry = $verifiedCarry[$id] ?? null;
            if ($carry !== null) {
                if (! is_array($carry) || (string) ($carry['payment_id'] ?? '') !== (string) $id
                    || ! is_string($carry['source_paid_before'] ?? null) || ! is_string($carry['source_paid_after'] ?? null)
                    || ! $exact->parse($carry['source_paid_before'])->isEqualTo($before)
                    || ! $exact->parse($carry['source_paid_after'])->isEqualTo($after)) $this->invalid();
                unset($verifiedCarry[$id]);
            }
            foreach (['team', 'personal'] as $ledger) {
                $value = $payment[$ledger.'_amount'] ?? null;
                if (! is_string($value) || ! preg_match('/^[0-9]{1,36}(?:\.[0-9]{1,18})?$/D', $value)) $this->invalid();
                if ($carry !== null) {
                    $expected = $carry[$ledger.'_amount'] ?? null;
                    if (! is_string($expected) || ! preg_match('/^[0-9]{1,36}(?:\.[0-9]{1,18})?$/D', $expected)) $this->invalid();
                } else {
                    $expected = app(CumulativeSettlementAllocation::class)->allocate(
                        $basis['source_remaining'], $basis[$ledger.'_remaining'], (string) $before,
                        (string) $after->minus($before), $basis[$ledger.'_currency']
                    )['payment'];
                }
                if (! BigDecimal::of($value)->isEqualTo($expected)) $this->invalid();
                if ($status === 'confirmed') $confirmed[$ledger] = $confirmed[$ledger]->plus($value);
            }
            if ($status === 'confirmed') $confirmedSource = $confirmedSource->plus($after->minus($before));
            if ($status !== 'rejected') $live[] = ['before' => $before, 'after' => $after];
        }

        usort($live, static fn (array $a, array $b): int => $a['before']->compareTo($b['before']));
        for ($i = 1; $i < count($live); $i++) {
            if ($live[$i]['before']->isLessThan($live[$i - 1]['after'])) $this->invalid();
        }
        if ($confirmedSource->isGreaterThan($source) || $verifiedCarry !== []) $this->invalid();
        $result = ['source_currency' => $basis['source_currency'],
            'source_remaining' => $exact->format($source->minus($confirmedSource))];
        foreach (['team', 'personal'] as $ledger) {
            $remaining = $balances[$ledger]->minus($confirmed[$ledger]);
            if ($remaining->isNegative()) $this->invalid();
            $currency = $basis[$ledger.'_currency'];
            $result[$ledger.'_currency'] = $ledger === $side ? $targetCurrency : $currency;
            $result[$ledger.'_remaining'] = $math->convert((string) $remaining, $ledger === $side ? $rate : '1',
                $result[$ledger.'_currency']);
        }
        $result['source_evidence'] = ['payments' => array_values($payments)];

        return $result;
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['amount' => __('lang.currency_conversion_amount_invalid')]);
    }
}
