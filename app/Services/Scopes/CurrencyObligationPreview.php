<?php

namespace App\Services\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Internal diagnostics; caller must authorize and fence all returned dependencies. */
final class CurrencyObligationPreview
{
    public function inspect(FinanceScope $scope): array
    {
        if (DB::transactionLevel() < 1) throw new LogicException('Obligation inspection requires a transaction.');
        $memberId = $scope->type === FinanceScopeType::Personal ? (int) $scope->owner_user_id : null;
        if ($scope->type === FinanceScopeType::Team) {
            $teams = collect([$scope]);
        } elseif ($memberId !== null) {
            $ids = app(ScopeChangeDependencies::class)->ids($scope, current: true);
            $teams = FinanceScope::query()->whereIn('id', $ids)->where('type', FinanceScopeType::Team->value)
                ->orderBy('id')->lockForUpdate()->get();
        } else {
            return [];
        }

        $issues = [];
        foreach ($teams as $team) {
            $inspection = app(TeamObligationCurrencyInspector::class)->inspect($team, $team->currency_code, current: true);
            array_push($issues, ...$this->blocking($team, $inspection, $memberId));
            array_push($issues, ...$this->unpricedLegacyIssues($team, $inspection, $memberId));
        }

        return $issues;
    }

    /** Reject unsupported mixed-currency legacy records in preview, before the publisher encounters them. */
    private function unpricedLegacyIssues(FinanceScope $team, array $inspection, ?int $memberId): array
    {
        $issues = [];
        foreach ($inspection['evidence']['settlements'] as $debt) {
            $id = (int) $debt['id'];
            if (isset($inspection['closed_history'][$id]) || ($memberId !== null && (int) $debt['member_user_id'] !== $memberId)) continue;
            if (DB::table('team_settlement_currency_bases')->where('settlement_id', $id)->lockForUpdate()->exists()) continue;
            $personal = FinanceScope::withTrashed()->where('type', FinanceScopeType::Personal->value)
                ->where('owner_user_id', $debt['member_user_id'])->orderBy('id')->lockForUpdate()->limit(2)->get();
            if ($personal->isEmpty()) continue;
            $scope = $personal->first();
            if ($personal->count() === 1 && ! $scope->trashed() && $scope->status === 'active'
                && $scope->currency_code === $team->currency_code) continue;
            $splitIds = collect($inspection['evidence']['splits'])->where('team_member_settlement_id', $id)->pluck('id')->all();
            $unsupported = $personal->count() !== 1 || $scope->trashed() || $scope->status !== 'active'
                || ! in_array($scope->currency_code, ['VND', 'USD'], true)
                || $splitIds === []
                || DB::table('team_settlement_payments')->where('settlement_id', $id)->lockForUpdate()->exists()
                || DB::table('settlement_adjustments')->where('team_member_settlement_id', $id)->lockForUpdate()->exists()
                || DB::table('team_split_currency_bases')->whereIn('split_id', $splitIds)->lockForUpdate()->exists();
            if ($unsupported) $issues[] = ['team_id' => (int) $team->id, 'code' => 'unpriced_legacy_requires_reconciliation',
                'entity' => 'settlement', 'id' => $id, 'settlement_id' => $id];
        }

        return $issues;
    }

    public function blocking(FinanceScope $team, array $inspection, ?int $memberId = null): array
    {
        $issues = [];
        $settlements = collect($inspection['evidence']['settlements'])->keyBy('id');
        $splits = collect($inspection['evidence']['splits'])->keyBy('id');
        $payments = collect($inspection['evidence']['payments'])->keyBy('id');
        foreach ($inspection['issues'] as $issue) {
            $settlementId = $issue['settlement_id'];
            if ($settlementId !== null) {
                $debt = $settlements->get($settlementId);
                if (! $debt) {
                    $row = $issue['entity'] === 'payment' ? $payments->get($issue['id']) : $splits->get($issue['id']);
                    if ($memberId !== null && (int) ($row['member_user_id'] ?? 0) !== $memberId) continue;
                } elseif (isset($inspection['closed_history'][$settlementId])
                    || ($memberId !== null && (int) $debt['member_user_id'] !== $memberId)) continue;
            } elseif ($issue['entity'] === 'split') {
                $split = $splits->get($issue['id']);
                if (! $split || ! in_array($split['status'], ['pending', 'included'], true)
                    || ($memberId !== null && (int) $split['member_user_id'] !== $memberId)) continue;
            } else {
                continue;
            }
            $issues[] = ['team_id' => (int) $team->id, ...$issue];
        }

        return $issues;
    }
}
