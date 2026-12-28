<?php

namespace App\Services\Scopes;

use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/** Validates a previously published two-ledger basis without inventing an exchange rate. */
final class ConvertedSettlementPaymentProof
{
    public function valid(array $payment, array $teamLeg, array $personalLeg, int $teamId, string $teamCurrency, bool $current): bool
    {
        $manual = DB::table('team_settlement_manual_rates')->where('payment_id', $payment['id'])
            ->when($current, fn ($query) => $query->lockForUpdate())->first();
        if ($manual) {
            $origin = DB::table('team_settlement_currency_bases')->where('id', $manual->basis_id)
                ->when($current, fn ($query) => $query->lockForUpdate())->first();
            try {
                return $origin && (int) $origin->settlement_id === (int) $payment['settlement_id']
                    && (int) $origin->team_scope_id === $teamId
                    && (int) $origin->personal_scope_id === (int) $personalLeg['finance_scope_id']
                    && (int) $manual->entered_by_user_id === (int) $payment['member_user_id']
                    && $teamCurrency === $teamLeg['currency_snapshot']
                    && $personalLeg['currency_snapshot'] === $personalLeg['scope_currency']
                    && $this->manualLegMatchesAudit($teamLeg, (string) $manual->team_amount, $manual->team_currency, $current)
                    && $this->manualLegMatchesAudit($personalLeg, (string) $manual->personal_amount, $manual->personal_currency, $current)
                    && ($manual->component_allocations === null
                        ? BigDecimal::of((string) $manual->personal_amount)->isEqualTo(
                            app(\App\Services\Finance\ManualSettlementRate::class)->personalAmount(
                                (string) $manual->team_amount, (string) $manual->rate, $manual->personal_currency
                            ))
                        : app(ManualSettlementAllocation::class)->valid($origin, $manual));
            } catch (\Throwable) {
                return false;
            }
        }
        $basis = DB::table('team_settlement_currency_bases as basis')
            ->join('migration_runs as run', 'run.id', '=', 'basis.migration_run_id')
            ->where('basis.settlement_id', $payment['settlement_id'])->orderByDesc('basis.version')
            ->when($current, fn ($query) => $query->lockForUpdate())
            ->first(['basis.*', 'run.status as run_status']);
        if (! $basis || $basis->run_status !== 'published' || (int) $basis->team_scope_id !== $teamId
            || (int) $basis->personal_scope_id !== (int) $personalLeg['finance_scope_id']
            || $basis->team_currency !== $teamCurrency || $basis->personal_currency !== $personalLeg['scope_currency']
            || $personalLeg['currency_snapshot'] !== $basis->personal_currency) return false;
        $proof = json_decode((string) $basis->source_evidence, true);
        if (! is_array($proof)) return false;
        $known = collect($proof['known_payments'] ?? $proof['payments'] ?? [])->firstWhere('id', $payment['id']);
        if (! is_array($known)) {
            // A new payment references the existing basis and records its exact source interval.
            $allocation = DB::table('team_settlement_currency_allocations')->where('basis_id', $basis->id)
                ->where('payment_id', $payment['id'])->when($current, fn ($query) => $query->lockForUpdate())->first();
            if (! $allocation || $basis->personal_remaining === null) return false;
            try {
                $exact = app(\App\Services\Finance\ExactObligationAmount::class);
                $before = $exact->parse((string) $allocation->source_paid_before);
                $after = $exact->parse((string) $allocation->source_paid_after);
                $part = $exact->format($after->minus($before));
                $allocator = app(\App\Services\Finance\CumulativeSettlementAllocation::class);
                foreach (['team' => $teamLeg, 'personal' => $personalLeg] as $side => $leg) {
                    $expected = $allocator->allocate((string) $basis->source_remaining, (string) $basis->{$side.'_remaining'},
                        $exact->format($before), $part, $basis->{$side.'_currency'})['payment'];
                    if (! BigDecimal::of($expected)->isEqualTo((string) $allocation->{$side.'_amount'})
                        || ! BigDecimal::of($expected)->isEqualTo((string) $leg['amount'])) return false;
                }
                return true;
            } catch (\Throwable) {
                return false;
            }
        }
        $previousStatus = $known['status'] ?? null;
        $reviewedReservation = $previousStatus === 'pending_confirmation'
            && in_array($payment['status'], ['pending_confirmation', 'confirmed', 'rejected'], true);
        if ($previousStatus !== $payment['status'] && ! $reviewedReservation) return false;
        if ($reviewedReservation) {
            $reservation = DB::table('team_settlement_currency_allocations')->where('basis_id', $basis->id)
                ->where('payment_id', $payment['id'])->when($current, fn ($query) => $query->lockForUpdate())->first();
            if (! $reservation || ! BigDecimal::of((string) $reservation->team_amount)->isEqualTo((string) $teamLeg['amount'])
                || ! BigDecimal::of((string) $reservation->personal_amount)->isEqualTo((string) $personalLeg['amount'])) return false;
        }
        if (! $this->legMatchesAuditOrOrigin($basis, $personalLeg, $current)) return false;
        if (BigDecimal::of((string) $payment['amount'])->isZero()
            && ! $this->legMatchesAuditOrOrigin($basis, $teamLeg, $current, requireAudit: true)) return false;

        return true;
    }

    /** Trace the saved payment amount through each published conversion of its own ledger. */
    private function manualLegMatchesAudit(array $leg, string $originAmount, string $originCurrency, bool $current): bool
    {
        $amount = $originAmount;
        $currency = $originCurrency;
        $items = DB::table('migration_items as item')->join('migration_runs as run', 'run.id', '=', 'item.migration_run_id')
            ->where('run.status', 'published')->where('run.run_type', 'currency_change')
            ->where('run.scope_id', $leg['finance_scope_id'])->where('item.source_table', 'transactions')
            ->where('item.source_key', (string) $leg['transaction_id'])->where('item.status', 'applied')
            ->orderBy('item.id')->when($current, fn ($query) => $query->lockForUpdate())
            ->get(['item.before_data', 'item.after_data', 'item.source_fingerprint']);
        foreach ($items as $item) {
            $before = json_decode((string) $item->before_data, true);
            $after = json_decode((string) $item->after_data, true);
            if (! is_array($before) || ! is_array($after) || ! is_string($item->source_fingerprint)
                || ! hash_equals($item->source_fingerprint, app(CurrencyAuditFingerprint::class)->for($before))
                || ($before['currency_snapshot'] ?? null) !== $currency || ! isset($before['amount'], $after['amount'], $after['currency_snapshot'])
                || ! BigDecimal::of((string) $before['amount'])->isEqualTo($amount)) return false;
            $amount = (string) $after['amount'];
            $currency = $after['currency_snapshot'];
        }

        return $currency === $leg['currency_snapshot'] && BigDecimal::of($amount)->isEqualTo((string) $leg['amount']);
    }

    private function legMatchesAuditOrOrigin(object $basis, array $leg, bool $current, bool $requireAudit = false): bool
    {
        $audit = DB::table('migration_items as item')->join('migration_runs as run', 'run.id', '=', 'item.migration_run_id')
            ->where('run.status', 'published')->where('run.run_type', 'currency_change')
            ->where('run.scope_id', $leg['finance_scope_id'])->where('item.source_table', 'transactions')
            ->where('item.source_key', (string) $leg['transaction_id'])->where('item.status', 'applied')
            ->orderByDesc('item.id')->when($current, fn ($query) => $query->lockForUpdate())
            ->first(['item.before_data', 'item.after_data', 'item.source_fingerprint']);
        if ($audit) {
            $before = json_decode((string) $audit->before_data, true);
            $after = json_decode((string) $audit->after_data, true);
            return is_array($before) && is_array($after) && is_string($audit->source_fingerprint)
                && hash_equals($audit->source_fingerprint, app(CurrencyAuditFingerprint::class)->for($before))
                && ($after['currency_snapshot'] ?? null) === $leg['currency_snapshot']
                && isset($after['amount']) && BigDecimal::of((string) $after['amount'])->isEqualTo((string) $leg['amount']);
        }
        if ($requireAudit) return false;
        $origin = DB::table('team_settlement_currency_bases')->where('settlement_id', $basis->settlement_id)
            ->whereNull('previous_basis_id')->when($current, fn ($query) => $query->lockForUpdate())->first();
        $evidence = $origin ? json_decode((string) $origin->source_evidence, true) : null;
        $saved = is_array($evidence) ? collect($evidence['links'] ?? [])->firstWhere('transaction_id', $leg['transaction_id']) : null;

        return is_array($saved) && ($saved['currency_snapshot'] ?? null) === $leg['currency_snapshot']
            && isset($saved['amount']) && BigDecimal::of((string) $saved['amount'])->isEqualTo((string) $leg['amount']);
    }
}
