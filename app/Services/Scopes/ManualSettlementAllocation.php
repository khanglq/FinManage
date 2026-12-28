<?php

namespace App\Services\Scopes;

use App\Services\Finance\CumulativeSettlementAllocation;
use App\Services\Finance\CurrencyConversionMath;
use App\Services\Finance\ManualSettlementRate;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Keep known components at their original basis; use the payer rate only for unpriced components. */
final class ManualSettlementAllocation
{
    public function hasUntrackedAdjustments(object $basis): bool
    {
        return $this->untrackedAdjustments($basis)->isNotEmpty();
    }

    public function requiresUserRate(object $basis): bool
    {
        if ($basis->personal_remaining !== null && empty(json_decode((string) $basis->source_evidence, true)['payment_components'])
            && ! $this->hasUntrackedAdjustments($basis)) return false;
        if ($basis->team_currency === $basis->personal_currency) return false;
        foreach ($this->components($basis) as $component) {
            if ($component['personal_amount'] === null
                && BigDecimal::of((string) ($component['max_team'] ?? $component['team_amount']))->isPositive()) return true;
        }

        return false;
    }

    public function valid(object $basis, object $manual): bool
    {
        try {
            $components = $this->components($basis);
            $entries = json_decode((string) $manual->component_allocations, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($entries) || $entries === []) return false;
            $team = BigDecimal::zero();
            $known = BigDecimal::zero();
            $unknown = BigDecimal::zero();
            $seen = [];
            foreach ($entries as $entry) {
                if (! is_array($entry) || ! isset($entry['split_id'], $entry['before'], $entry['after'], $entry['team_amount'])
                    || ! array_key_exists('personal_amount', $entry)) return false;
                $id = (string) $entry['split_id'];
                $component = $components[$id] ?? null;
                if (! $component) return false;
                if (isset($component['reserved_payment_id']) && (int) $component['reserved_payment_id'] !== (int) $manual->payment_id
                    && $this->reservationIsActive((int) $component['reserved_payment_id'], (int) $basis->settlement_id)) return false;
                $before = BigDecimal::of((string) $entry['before']);
                $after = BigDecimal::of((string) $entry['after']);
                $part = BigDecimal::of((string) $entry['team_amount']);
                if ($before->isNegative() || $part->isLessThanOrEqualTo(0) || ! $after->minus($before)->isEqualTo($part)
                    || $after->isGreaterThan((string) $component['team_amount'])) return false;
                foreach ($seen[$id] ?? [] as [$start, $end]) {
                    if ($before->isLessThan($end) && $after->isGreaterThan($start)) return false;
                }
                $seen[$id][] = [$before, $after];
                if ($component['personal_amount'] === null) {
                    if ($entry['personal_amount'] !== null) return false;
                    $unknown = $unknown->plus($part);
                } else {
                    $expected = app(CumulativeSettlementAllocation::class)->allocate(
                        (string) $component['team_amount'], (string) $component['personal_amount'],
                        (string) $before, (string) $part, $basis->personal_currency
                    )['payment'];
                    if ($entry['personal_amount'] === null || ! BigDecimal::of((string) $entry['personal_amount'])->isEqualTo($expected)) return false;
                    $known = $known->plus($expected);
                }
                $team = $team->plus($part);
            }
            $converted = $unknown->isZero() ? '0' : app(ManualSettlementRate::class)
                ->personalAmount((string) $unknown, (string) $manual->rate, $basis->personal_currency);
            $status = DB::table('team_settlement_payments')->where('id', $manual->payment_id)->value('status');
            if (in_array($status, ['pending_confirmation', 'confirmed'], true)) {
                $others = DB::table('team_settlement_manual_rates as m')->join('team_settlement_payments as p', 'p.id', '=', 'm.payment_id')
                    ->where('m.basis_id', $basis->id)->where('m.payment_id', '!=', $manual->payment_id)
                    ->whereIn('p.status', ['pending_confirmation', 'confirmed'])->get(['m.component_allocations']);
                foreach ($others as $other) {
                    $ranges = json_decode((string) $other->component_allocations, true, flags: JSON_THROW_ON_ERROR);
                    if (! is_array($ranges)) return false;
                    foreach ($ranges as $range) {
                        if (! isset($range['split_id'], $range['before'], $range['after'])) return false;
                        foreach ($seen[(string) $range['split_id']] ?? [] as [$start, $end]) {
                            if (BigDecimal::of((string) $range['before'])->isLessThan($end)
                                && BigDecimal::of((string) $range['after'])->isGreaterThan($start)) return false;
                        }
                    }
                }
            }

            return $team->isEqualTo((string) $manual->team_amount)
                && $known->plus($converted)->isEqualTo((string) $manual->personal_amount);
        } catch (\Throwable) {
            return false;
        }
    }

    public function plan(object $basis, string $teamAmount, string $rate): array
    {
        $components = $this->components($basis);
        app(CurrencyConversionMath::class)->convert('0', $rate, $basis->personal_currency);
        $prior = DB::table('team_settlement_manual_rates as m')->join('team_settlement_payments as p', 'p.id', '=', 'm.payment_id')
            ->where('m.basis_id', $basis->id)->whereIn('p.status', ['pending_confirmation', 'confirmed'])
            ->orderBy('m.id')->lockForUpdate()->get(['m.component_allocations']);
        $ranges = [];
        foreach ($prior as $row) {
            $saved = json_decode((string) $row->component_allocations, true);
            if (! is_array($saved)) $this->invalid();
            foreach ($saved as $entry) {
                if (! isset($entry['split_id'], $entry['before'], $entry['after'])) $this->invalid();
                $ranges[(string) $entry['split_id']][] = [BigDecimal::of((string) $entry['before']), BigDecimal::of((string) $entry['after'])];
            }
        }
        if ($basis->personal_remaining !== null) {
            $key = 'basis:'.$basis->id;
            $allocations = DB::table('team_settlement_currency_allocations as a')
                ->join('team_settlement_payments as p', 'p.id', '=', 'a.payment_id')
                ->where('a.basis_id', $basis->id)->whereIn('p.status', ['pending_confirmation', 'confirmed'])
                ->orderBy('a.id')->lockForUpdate()->get(['a.source_paid_before', 'a.source_paid_after']);
            $exact = app(\App\Services\Finance\ExactObligationAmount::class);
            foreach ($allocations as $allocation) {
                $before = $exact->parse((string) $allocation->source_paid_before);
                $after = $exact->parse((string) $allocation->source_paid_after);
                $map = fn ($part) => $part->isZero() ? '0' : app(CumulativeSettlementAllocation::class)->allocate(
                    (string) $basis->source_remaining, (string) $basis->team_remaining, '0',
                    $exact->format($part), $basis->team_currency
                )['payment'];
                $ranges[$key][] = [BigDecimal::of($map($before)), BigDecimal::of($map($after))];
            }
        }
        // A known amount has a fixed basis. Pay those components before using a user rate.
        uasort($components, static fn ($a, $b) => ($a['personal_amount'] === null) <=> ($b['personal_amount'] === null));
        $remaining = BigDecimal::of($teamAmount);
        $known = BigDecimal::zero();
        $unknown = BigDecimal::zero();
        $entries = [];
        foreach ($components as $id => $component) {
            if (isset($component['reserved_payment_id'])
                && $this->reservationIsActive((int) $component['reserved_payment_id'], (int) $basis->settlement_id)) continue;
            $total = BigDecimal::of((string) ($component['max_team'] ?? $component['team_amount']));
            $basisTotal = BigDecimal::of((string) $component['team_amount']);
            $used = $ranges[$id] ?? [];
            usort($used, static fn ($a, $b) => $a[0]->compareTo($b[0]));
            $last = BigDecimal::zero();
            $used[] = [$total, $total];
            foreach ($used as [$before, $after]) {
                if ($before->isLessThan($last) || $after->isLessThan($before) || $after->isGreaterThan($total)) $this->invalid();
                $gap = $before->minus($last);
                $part = $remaining->isLessThan($gap) ? $remaining : $gap;
                if ($part->isGreaterThan(0)) {
                    $entry = ['split_id' => (string) $id, 'before' => (string) $last, 'after' => (string) $last->plus($part),
                        'team_amount' => (string) $part, 'personal_amount' => null];
                    if ($component['personal_amount'] === null) {
                        $unknown = $unknown->plus($part);
                    } else {
                        $entry['personal_amount'] = app(CumulativeSettlementAllocation::class)->allocate(
                            (string) $basisTotal, (string) $component['personal_amount'], (string) $last, (string) $part,
                            $basis->personal_currency
                        )['payment'];
                        $known = $known->plus($entry['personal_amount']);
                    }
                    $entries[] = $entry;
                    $remaining = $remaining->minus($part);
                }
                $last = $after;
                if ($remaining->isZero()) break 2;
            }
        }
        if (! $remaining->isZero()) $this->invalid();
        $converted = $unknown->isZero() ? '0' : app(ManualSettlementRate::class)->personalAmount((string) $unknown, $rate, $basis->personal_currency);
        $personal = $known->plus($converted);
        if ($personal->isZero()) $this->invalid();

        return ['personal_amount' => (string) $personal->toScale(3),
            'component_allocations' => json_encode($entries, JSON_THROW_ON_ERROR)];
    }

    /** Reconstruct remaining component slices and retain each outstanding reservation. */
    public function remainingComponents(object $basis): array
    {
        $components = $this->components($basis);
        $regular = DB::table('team_settlement_currency_allocations as a')
            ->join('team_settlement_payments as p', 'p.id', '=', 'a.payment_id')
            ->where('a.basis_id', $basis->id)->whereIn('p.status', ['confirmed', 'pending_confirmation'])
            ->lockForUpdate()->exists();
        if ($regular) $this->invalid();
        $manuals = DB::table('team_settlement_manual_rates as m')
            ->join('team_settlement_payments as p', 'p.id', '=', 'm.payment_id')
            ->where('m.basis_id', $basis->id)->orderBy('m.id')->lockForUpdate()
            ->get(['m.*', 'p.status as payment_status']);
        $ranges = [];
        foreach ($components as $id => $component) {
            if (! isset($component['reserved_payment_id'])) continue;
            $payment = DB::table('team_settlement_payments')->where('id', $component['reserved_payment_id'])
                ->where('settlement_id', $basis->settlement_id)->lockForUpdate()->first(['id', 'status']);
            if (! $payment || ! in_array($payment->status, ['confirmed', 'pending_confirmation', 'rejected'], true)) $this->invalid();
            if ($payment->status !== 'rejected') $ranges[$id][] = ['before' => '0', 'after' => (string) $component['team_amount'],
                'status' => $payment->status, 'payment_id' => (int) $payment->id];
        }
        foreach ($manuals as $manual) {
            if (! $this->valid($basis, $manual)) $this->invalid();
            if ($manual->payment_status === 'rejected') continue;
            foreach (json_decode((string) $manual->component_allocations, true, flags: JSON_THROW_ON_ERROR) as $entry) {
                $id = (string) $entry['split_id'];
                if (! isset($components[$id])) $this->invalid();
                $ranges[$id][] = ['before' => (string) $entry['before'], 'after' => (string) $entry['after'],
                    'status' => $manual->payment_status, 'payment_id' => (int) $manual->payment_id];
            }
        }
        $result = [];
        $sequence = 0;
        foreach ($components as $id => $component) {
            $total = BigDecimal::of((string) $component['team_amount']);
            if ($total->isNegative()) $this->invalid();
            if ($total->isZero()) {
                if (isset($component['reserved_payment_id'])) {
                    $status = DB::table('team_settlement_payments')->where('id', $component['reserved_payment_id'])
                        ->where('settlement_id', $basis->settlement_id)->lockForUpdate()->value('status');
                    if ($status === 'confirmed') continue;
                    if ($status === 'rejected') unset($component['reserved_payment_id']);
                    elseif ($status !== 'pending_confirmation') $this->invalid();
                }
                $result[$id] = $component;
                continue;
            }
            $occupied = $ranges[$id] ?? [];
            usort($occupied, fn ($a, $b) => BigDecimal::of($a['before'])->compareTo($b['before']));
            $cursor = BigDecimal::zero();
            $occupied[] = ['before' => (string) $total, 'after' => (string) $total, 'status' => 'end', 'payment_id' => null];
            $add = function (BigDecimal $before, BigDecimal $after, ?int $reserved) use (&$result, &$sequence, $basis, $component, $total): void {
                $amount = $after->minus($before);
                if ($amount->isZero()) return;
                $key = 'slice:'.$basis->id.':'.(++$sequence);
                $personal = $component['personal_amount'] === null ? null : app(CumulativeSettlementAllocation::class)->allocate(
                    (string) $total, (string) $component['personal_amount'], (string) $before, (string) $amount, $basis->personal_currency)['payment'];
                $result[$key] = ['key' => $key, 'team_amount' => (string) $amount, 'personal_amount' => $personal];
                if ($reserved !== null) $result[$key]['reserved_payment_id'] = $reserved;
            };
            foreach ($occupied as $range) {
                $before = BigDecimal::of($range['before']);
                $after = BigDecimal::of($range['after']);
                if ($before->isLessThan($cursor) || $after->isLessThan($before) || $after->isGreaterThan($total)) $this->invalid();
                $add($cursor, $before, null);
                if ($range['status'] === 'pending_confirmation') $add($before, $after, $range['payment_id']);
                $cursor = $after;
            }
        }
        return $result;
    }

    private function components(object $basis): array
    {
        $proof = json_decode((string) $basis->source_evidence, true);
        if (is_array($proof) && isset($proof['payment_components'])) {
            $components = [];
            $team = BigDecimal::zero();
            $personal = BigDecimal::zero();
            $allKnown = true;
            foreach ($proof['payment_components'] as $entry) {
                if (! is_array($entry) || ! isset($entry['key'], $entry['team_amount'])
                    || ! array_key_exists('personal_amount', $entry) || isset($components[$entry['key']])) $this->invalid();
                $components[$entry['key']] = $entry;
                $team = $team->plus((string) $entry['team_amount']);
                if ($entry['personal_amount'] === null) $allKnown = false;
                else $personal = $personal->plus((string) $entry['personal_amount']);
            }
            if (! $team->isEqualTo((string) $basis->team_remaining)
                || ($allKnown ? ($basis->personal_remaining === null
                    || ! $personal->isEqualTo((string) $basis->personal_remaining)) : $basis->personal_remaining !== null)) $this->invalid();
            $trackedAdjustments = array_map('intval', $proof['tracked_adjustment_ids'] ?? []);
        } elseif ($basis->personal_remaining !== null && $this->hasUntrackedAdjustments($basis)) {
            $components = ['basis:'.$basis->id => ['team_amount' => (string) $basis->team_remaining,
                'personal_amount' => (string) $basis->personal_remaining]];
            $trackedAdjustments = $this->trackedAdjustmentIds($basis);
        } else {
        $entries = is_array($proof) ? ($proof['components'] ?? $proof['splits'] ?? null) : null;
        if (! is_array($entries) || $entries === []) $this->invalid();
        $settlement = DB::table('team_member_settlements')->where('id', $basis->settlement_id)->lockForUpdate()->first();
        $splits = DB::table('team_transaction_splits')->where('team_member_settlement_id', $basis->settlement_id)
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if (! $settlement || count($entries) !== $splits->count()) $this->invalid();
        $components = [];
        $total = BigDecimal::zero();
        $currentTotal = BigDecimal::zero();
        foreach ($entries as $entry) {
            if (! is_array($entry) || ! isset($entry['split_id'], $entry['team_amount'])
                || ! array_key_exists('personal_amount', $entry) || isset($components[(string) $entry['split_id']])) $this->invalid();
            $split = $splits->get($entry['split_id']);
            if (! $split || $split->status !== 'included' || (int) $split->finance_scope_id !== (int) $basis->team_scope_id
                || (int) $split->member_user_id !== (int) $settlement->member_user_id
                || ! $this->splitMatchesOrigin($basis, $split, (string) $entry['team_amount'])) $this->invalid();
            $components[(string) $entry['split_id']] = $entry;
            $total = $total->plus((string) $entry['team_amount']);
            $currentTotal = $currentTotal->plus((string) $split->amount);
        }
        if (! $currentTotal->isEqualTo((string) $settlement->amount_due)
            || ! $total->isEqualTo((string) $basis->team_remaining)) $this->invalid();
            $trackedAdjustments = [];
        }
        $decrease = BigDecimal::zero();
        $nextBasis = DB::table('team_settlement_currency_bases')->where('settlement_id', $basis->settlement_id)
            ->where('version', '>', $basis->version)->orderBy('version')->lockForUpdate()->first();
        $nextProof = $nextBasis ? json_decode((string) $nextBasis->source_evidence, true) : null;
        $historicalAdjustments = is_array($nextProof) && isset($nextProof['tracked_adjustment_ids'])
            ? array_map('intval', $nextProof['tracked_adjustment_ids']) : null;
        foreach (DB::table('settlement_adjustments')->where('team_member_settlement_id', $basis->settlement_id)
            ->orderBy('id')->lockForUpdate()->get(['id', 'amount']) as $adjustment) {
            if (in_array((int) $adjustment->id, $trackedAdjustments, true)) continue;
            if ($historicalAdjustments !== null && ! in_array((int) $adjustment->id, $historicalAdjustments, true)) continue;
            $amount = BigDecimal::of($this->adjustmentOriginAmount($basis, $adjustment));
            if ($amount->isNegative()) $decrease = $decrease->plus($amount->negated());
            elseif ($amount->isGreaterThan(0)) {
                $components['adjustment:'.$adjustment->id] = ['team_amount' => (string) $amount, 'personal_amount' => null];
            }
        }
        if (! $decrease->isZero()) {
            $minimum = [];
            $saved = DB::table('team_settlement_manual_rates as m')->join('team_settlement_payments as p', 'p.id', '=', 'm.payment_id')
                ->where('m.basis_id', $basis->id)->whereIn('p.status', ['pending_confirmation', 'confirmed'])
                ->orderBy('m.id')->lockForUpdate()->get(['m.component_allocations']);
            foreach ($saved as $row) {
                $allocations = json_decode((string) $row->component_allocations, true);
                if (! is_array($allocations)) $this->invalid();
                foreach ($allocations as $entry) {
                    if (! isset($entry['split_id'], $entry['after'])) $this->invalid();
                    $id = (string) $entry['split_id'];
                    $after = BigDecimal::of((string) $entry['after']);
                    if (! isset($minimum[$id]) || $after->isGreaterThan($minimum[$id])) $minimum[$id] = $after;
                }
            }
            $order = array_keys($components);
            usort($order, fn ($a, $b) => ($components[$b]['personal_amount'] === null) <=> ($components[$a]['personal_amount'] === null));
            foreach ($order as $id) {
                $total = BigDecimal::of((string) $components[$id]['team_amount']);
                $available = $total->minus($minimum[$id] ?? BigDecimal::zero());
                if ($available->isNegative()) $this->invalid();
                $part = $decrease->isLessThan($available) ? $decrease : $available;
                $components[$id]['max_team'] = (string) $total->minus($part);
                $decrease = $decrease->minus($part);
                if ($decrease->isZero()) break;
            }
            if (! $decrease->isZero()) $this->invalid();
        }

        return $components;
    }

    private function untrackedAdjustments(object $basis): \Illuminate\Support\Collection
    {
        return DB::table('settlement_adjustments')->where('team_member_settlement_id', $basis->settlement_id)
            ->whereNotIn('id', $this->trackedAdjustmentIds($basis))->orderBy('id')->lockForUpdate()->get(['id', 'amount']);
    }

    private function reservationIsActive(int $paymentId, int $settlementId): bool
    {
        $status = DB::table('team_settlement_payments')->where('id', $paymentId)->where('settlement_id', $settlementId)
            ->lockForUpdate()->value('status');
        if (! in_array($status, ['confirmed', 'pending_confirmation', 'rejected'], true)) $this->invalid();
        return $status !== 'rejected';
    }

    private function splitMatchesOrigin(object $basis, object $split, string $original): bool
    {
        $amount = $original;
        $currency = $basis->team_currency;
        $items = DB::table('migration_items as item')->join('migration_runs as run', 'run.id', '=', 'item.migration_run_id')
            ->where('run.status', 'published')->where('run.run_type', 'currency_change')->where('run.scope_id', $basis->team_scope_id)
            ->where('item.source_table', 'team_transaction_splits')->where('item.source_key', (string) $split->id)
            ->whereIn('item.migration_run_id', DB::table('team_settlement_currency_bases')
                ->where('settlement_id', $basis->settlement_id)->where('version', '>', $basis->version)->select('migration_run_id'))
            ->where('item.status', 'applied')->orderBy('item.id')->lockForUpdate()
            ->get(['item.before_data', 'item.after_data', 'item.source_fingerprint', 'run.options']);
        $started = false;
        foreach ($items as $item) {
            $before = json_decode((string) $item->before_data, true);
            $after = json_decode((string) $item->after_data, true);
            $options = json_decode((string) $item->options, true);
            if (! $started && (! is_array($before) || ! isset($before['amount'])
                || ! BigDecimal::of((string) $before['amount'])->isEqualTo($amount)
                || ($options['from'] ?? null) !== $currency)) continue;
            $started = true;
            if (! is_array($before) || ! is_array($after) || ! is_array($options) || ! is_string($item->source_fingerprint)
                || ! hash_equals($item->source_fingerprint, app(CurrencyAuditFingerprint::class)->for($before))
                || ! isset($before['amount'], $after['amount'], $options['to'])
                || ($options['from'] ?? null) !== $currency || ! BigDecimal::of((string) $before['amount'])->isEqualTo($amount)) return false;
            $amount = (string) $after['amount'];
            $currency = $options['to'];
        }
        $currentCurrency = DB::table('finance_scopes')->where('id', $basis->team_scope_id)->lockForUpdate()->value('currency_code');
        return $currency === $currentCurrency && BigDecimal::of($amount)->isEqualTo((string) $split->amount);
    }

    private function adjustmentOriginAmount(object $basis, object $adjustment): string
    {
        $items = DB::table('migration_items as item')->join('migration_runs as run', 'run.id', '=', 'item.migration_run_id')
            ->where('run.status', 'published')->where('run.run_type', 'currency_change')->where('run.scope_id', $basis->team_scope_id)
            ->where('item.source_table', 'settlement_adjustments')->where('item.source_key', (string) $adjustment->id)
            ->whereIn('item.migration_run_id', DB::table('team_settlement_currency_bases')
                ->where('settlement_id', $basis->settlement_id)->where('version', '>', $basis->version)->select('migration_run_id'))
            ->where('item.status', 'applied')->orderBy('item.id')->lockForUpdate()
            ->get(['item.before_data', 'item.after_data', 'item.source_fingerprint', 'run.options']);
        if ($items->isEmpty()) return (string) $adjustment->amount;
        $original = null;
        $amount = null;
        $currency = $basis->team_currency;
        foreach ($items as $item) {
            $before = json_decode((string) $item->before_data, true);
            $after = json_decode((string) $item->after_data, true);
            $options = json_decode((string) $item->options, true);
            if (! is_array($before) || ! is_array($after) || ! is_array($options) || ! is_string($item->source_fingerprint)
                || ! hash_equals($item->source_fingerprint, app(CurrencyAuditFingerprint::class)->for($before))
                || ! isset($before['amount'], $after['amount'], $options['to']) || ($options['from'] ?? null) !== $currency
                || ($amount !== null && ! BigDecimal::of((string) $before['amount'])->isEqualTo($amount))) $this->invalid();
            $original ??= (string) $before['amount'];
            $amount = (string) $after['amount'];
            $currency = $options['to'];
        }
        if (! BigDecimal::of((string) $adjustment->amount)->isEqualTo((string) $amount)) $this->invalid();
        return $original;
    }

    private function trackedAdjustmentIds(object $basis): array
    {
        $tracked = DB::table('migration_items as item')->join('migration_runs as run', 'run.id', '=', 'item.migration_run_id')
            ->where('run.scope_id', $basis->team_scope_id)->where('run.run_type', 'currency_change')
            ->where('run.status', 'published')->where('item.source_table', 'settlement_adjustments')
            ->whereNotIn('run.id', DB::table('team_settlement_currency_bases')->where('settlement_id', $basis->settlement_id)
                ->where('version', '>', $basis->version)->whereNotNull('migration_run_id')->select('migration_run_id'))
            ->where('item.status', 'applied')->pluck('item.source_key')->map(fn ($id): int => (int) $id)->all();
        $cursor = $basis;
        while ($cursor) {
            $proof = json_decode((string) $cursor->source_evidence, true);
            foreach (($proof['adjustments'] ?? []) as $entry) if (isset($entry['id'])) $tracked[] = (int) $entry['id'];
            foreach (($proof['tracked_adjustment_ids'] ?? []) as $id) $tracked[] = (int) $id;
            $cursor = $cursor->previous_basis_id
                ? DB::table('team_settlement_currency_bases')->where('id', $cursor->previous_basis_id)->lockForUpdate()->first()
                : null;
        }

        return array_values(array_unique($tracked));
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['amount' => __('lang.currency_conversion_amount_invalid')]);
    }
}
