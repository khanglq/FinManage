<?php

namespace App\Services\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\Transaction;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/** Resolves the real transaction on this ledger, rejecting incomplete or altered links. */
final class ContributionCurrencyInspector
{
    /** @return list<int>|null */
    public function transactionIds(FinanceScope $scope): ?array
    {
        $query = DB::table('team_contributions')->orderBy('id')->lockForUpdate();
        if ($scope->type === FinanceScopeType::Team) {
            $query->where('finance_scope_id', $scope->id);
        } else {
            $query->where('contributor_user_id', $scope->owner_user_id)->where('entry_mode', 'member_personal');
        }
        $ids = [];
        foreach ($query->get() as $contribution) {
            $operation = DB::table('finance_operations')->where('id', $contribution->finance_operation_id)->lockForUpdate()->first();
            $links = DB::table('finance_operation_transactions')->where('finance_operation_id', $contribution->finance_operation_id)
                ->orderBy('id')->lockForUpdate()->get();
            $teamLinks = $links->where('role', 'team_inflow')->values();
            if ($teamLinks->count() !== 1 || $links->where('role', 'personal_outflow')->count() > 1) return null;
            $teamLink = $teamLinks->first();
            $team = Transaction::withTrashed()->whereKey($teamLink->transaction_id)->lockForUpdate()->first();
            $teamScope = FinanceScope::withTrashed()->whereKey($contribution->finance_scope_id)->lockForUpdate()->first();
            $personalLink = $links->firstWhere('role', 'personal_outflow');
            $personal = $personalLink ? Transaction::withTrashed()->whereKey($personalLink->transaction_id)->lockForUpdate()->first() : null;
            $expectedStatus = match ($operation->status ?? null) {
                'pending_confirmation' => 'pending_confirmation', 'confirmed' => 'settled', 'rejected' => 'rejected', default => null,
            };
            if (! $operation || $operation->type !== 'team_contribution' || ! $team || ! $teamScope
                || $teamScope->type !== FinanceScopeType::Team || ! $expectedStatus
                || (int) $team->finance_scope_id !== (int) $contribution->finance_scope_id
                || $team->type !== 'income' || $team->status !== $expectedStatus
                || $team->currency_snapshot !== $teamScope->currency_code
                || ! BigDecimal::of((string) $team->amount)->isEqualTo((string) $contribution->amount)) return null;
            if ($contribution->entry_mode === 'member_personal') {
                $personalScope = $personal ? FinanceScope::withTrashed()->whereKey($personal->finance_scope_id)->lockForUpdate()->first() : null;
                if ($links->count() !== 2 || ! $personal || ! $personalScope || $personalScope->type !== FinanceScopeType::Personal
                    || (int) $personalScope->owner_user_id !== (int) $contribution->contributor_user_id
                    || (int) $operation->initiated_by_user_id !== (int) $contribution->contributor_user_id
                    || (int) $personal->created_by_user_id !== (int) $contribution->contributor_user_id
                    || (int) $team->created_by_user_id !== (int) $contribution->contributor_user_id
                    || $personal->type !== 'expense' || $personal->status !== 'settled'
                    || $personal->currency_snapshot !== $personalScope->currency_code
                    || ! app(ContributionCurrencyProof::class)->matches($team, $personal)) return null;
            } elseif ($contribution->entry_mode !== 'team_recorded' || $links->count() !== 1 || $personal) {
                return null;
            }
            $chosen = $scope->type === FinanceScopeType::Team ? $team : $personal;
            if (! $chosen || (int) $chosen->finance_scope_id !== (int) $scope->id
                || $chosen->currency_snapshot !== $scope->currency_code) return null;
            $ids[] = (int) $chosen->id;
        }

        return $ids;
    }
}
