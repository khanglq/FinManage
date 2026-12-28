<?php

namespace App\Services\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;

/**
 * Internal, read-only reconstruction of an unconverted, reconciled legacy obligation.
 * A publisher must authorize the actor and hold both scope fences when using this result.
 */
final class LegacyTeamSettlementBasis
{
    public function reconstruct(int $settlementId, FinanceScope $team, ?FinanceScope $personal, bool $current = false): array
    {
        $currency = $team->currency_code;
        if ($team->type !== FinanceScopeType::Team || $team->status !== 'active' || $team->trashed()
            || ! in_array($currency, ['VND', 'USD'], true)
            || ($personal && ($personal->type !== FinanceScopeType::Personal || $personal->status !== 'active'
                || $personal->trashed() || ! in_array($personal->currency_code, ['VND', 'USD'], true)))) {
            $this->invalid();
        }
        $inspection = app(TeamObligationCurrencyInspector::class)->inspect($team, $currency, current: $current);
        if (collect($inspection['issues'])->contains(fn (array $issue): bool =>
            (int) ($issue['settlement_id'] ?? 0) === $settlementId)) $this->invalid();
        $evidence = $inspection['evidence'];
        $settlement = collect($evidence['settlements'])->firstWhere('id', $settlementId);
        if (! $settlement || ($personal && (int) $settlement['member_user_id'] !== (int) $personal->owner_user_id)) $this->invalid();
        if (! $personal) {
            $personalQuery = FinanceScope::withTrashed()->where('type', FinanceScopeType::Personal->value)
                ->where('owner_user_id', $settlement['member_user_id']);
            if ($current) $personalQuery->lockForUpdate();
            if ($personalQuery->first(['id'])) $this->invalid();
        }

        $splits = collect($evidence['splits'])->where('team_member_settlement_id', $settlementId)->values()->all();
        $adjustments = collect($evidence['adjustments'])->where('team_member_settlement_id', $settlementId)->values()->all();
        $payments = collect($evidence['payments'])->where('settlement_id', $settlementId)->values()->all();
        $links = collect($evidence['paymentLinks'])->whereIn('finance_operation_id', array_column($payments, 'finance_operation_id'))->values()->all();
        if (! $personal && $payments !== []) $this->invalid();
        $unpriced = $personal && $personal->currency_code !== $currency;
        if ($unpriced && ($payments !== [] || $adjustments !== [] || $splits === []
            || DB::table('team_split_currency_bases')->whereIn('split_id', array_column($splits, 'id'))
                ->when($current, fn ($query) => $query->lockForUpdate())->exists())) {
            // Existing mixed history needs its own verified basis; do not infer a rate.
            $this->invalid();
        }
        $due = BigDecimal::of((string) $settlement['amount_due']);
        foreach ($adjustments as $adjustment) $due = $due->plus((string) $adjustment['amount']);
        $paid = BigDecimal::zero();
        foreach ($payments as $payment) {
            if ($payment['status'] === 'confirmed') $paid = $paid->plus((string) $payment['amount']);
        }
        if (! $paid->isEqualTo((string) $settlement['amount_paid']) || $due->isLessThan($paid)) $this->invalid();
        $remaining = $due->minus($paid);
        $proof = compact('settlement', 'splits', 'adjustments', 'payments', 'links');
        if ($unpriced) $proof['components'] = array_map(fn (array $split): array => [
            'split_id' => (int) $split['id'], 'team_amount' => (string) $split['amount'], 'personal_amount' => null,
        ], $splits);

        return [
            'settlement_id' => $settlementId,
            'team_scope_id' => (int) $team->id,
            'personal_scope_id' => $personal ? (int) $personal->id : null,
            'source_currency' => $currency,
            'source_remaining' => (string) $remaining->toScale(18),
            'team_currency' => $currency,
            'team_remaining' => (string) $remaining->toScale(3),
            'personal_currency' => $personal ? $personal->currency_code : null,
            'personal_remaining' => $personal && ! $unpriced ? (string) $remaining->toScale(3) : null,
            'source_evidence' => $proof,
        ];
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['currency' => __('lang.scope_currency_unreconciled')]);
    }
}
