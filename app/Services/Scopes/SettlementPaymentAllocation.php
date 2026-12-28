<?php

namespace App\Services\Scopes;

use App\Services\Finance\CumulativeSettlementAllocation;
use App\Services\Finance\ExactObligationAmount;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Reserve the next portion of an existing, reconciled two-ledger basis. */
final class SettlementPaymentAllocation
{
    public function plan(object $basis, string $amount): array
    {
        if ($basis->personal_remaining === null || ! $basis->personal_currency
            || BigDecimal::of((string) $basis->team_remaining)->isZero()) $this->invalid();
        $exact = app(ExactObligationAmount::class);
        $source = $exact->parse((string) $basis->source_remaining);
        $paid = BigRational::zero();
        $rows = DB::table('team_settlement_currency_allocations as a')
            ->join('team_settlement_payments as p', 'p.id', '=', 'a.payment_id')
            ->where('a.basis_id', $basis->id)->whereIn('p.status', ['pending_confirmation', 'confirmed'])
            ->orderBy('a.id')->lockForUpdate()->get(['a.source_paid_before', 'a.source_paid_after']);
        $portion = $source->multipliedBy($amount)->dividedBy((string) $basis->team_remaining);
        $ranges = $rows->map(fn ($row): array => [
            'before' => $exact->parse((string) $row->source_paid_before),
            'after' => $exact->parse((string) $row->source_paid_after),
        ])->sort(fn ($a, $b) => $a['before']->compareTo($b['before']))->values();
        $free = null;
        foreach ($ranges as $range) {
            if ($range['before']->isLessThan($paid) || $range['after']->isLessThanOrEqualTo($range['before'])) $this->invalid();
            if ($free === null && $paid->plus($portion)->isLessThanOrEqualTo($range['before'])) $free = $paid;
            $paid = $range['after'];
        }
        $paid = $free ?? $paid;
        if ($paid->plus($portion)->isGreaterThan($source)) $this->invalid();
        $allocator = app(CumulativeSettlementAllocation::class);
        $start = $exact->format($paid);
        $part = $exact->format($portion);
        $team = $allocator->allocate((string) $basis->source_remaining, (string) $basis->team_remaining,
            $start, $part, $basis->team_currency)['payment'];
        if (! BigDecimal::of($team)->isEqualTo($amount)) $this->invalid();
        $personal = $allocator->allocate((string) $basis->source_remaining, (string) $basis->personal_remaining,
            $start, $part, $basis->personal_currency)['payment'];

        return ['basis_id' => (int) $basis->id, 'source_paid_before' => $start,
            'source_paid_after' => $exact->format($paid->plus($portion)),
            'team_amount' => $team, 'personal_amount' => $personal];
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['amount' => __('lang.currency_conversion_amount_invalid')]);
    }
}
