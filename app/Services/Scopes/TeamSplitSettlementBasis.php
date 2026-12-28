<?php

namespace App\Services\Scopes;

use App\Models\FinanceScope;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Carries pending split values into a newly closed settlement without changing either ledger. */
final class TeamSplitSettlementBasis
{
    /** Returns reconciled split components when part of the Personal value is still unknown. */
    public function unpricedComponents(object $basis): array
    {
        $proof = json_decode((string) $basis->source_evidence, true);
        $components = is_array($proof) ? ($proof['components'] ?? $proof['splits'] ?? null) : null;
        if (! is_array($components) || $components === []) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        $settlement = DB::table('team_member_settlements')->where('id', $basis->settlement_id)->lockForUpdate()->first();
        $splits = DB::table('team_transaction_splits')->where('team_member_settlement_id', $basis->settlement_id)
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if (! $settlement || count($components) !== $splits->count()
            || DB::table('settlement_adjustments')->where('team_member_settlement_id', $basis->settlement_id)->lockForUpdate()->exists()) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $sum = BigDecimal::zero();
        $result = [];
        foreach ($components as $entry) {
            if (! is_array($entry) || ! isset($entry['split_id'], $entry['team_amount'])
                || ! array_key_exists('personal_amount', $entry) || isset($result[$entry['split_id']])) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $split = $splits->get($entry['split_id']);
            if (! $split || $split->status !== 'included' || (int) $split->finance_scope_id !== (int) $basis->team_scope_id
                || (int) $split->member_user_id !== (int) $settlement->member_user_id
                || ! BigDecimal::of((string) $split->amount)->isEqualTo((string) $entry['team_amount'])) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $sum = $sum->plus((string) $entry['team_amount']);
            $result[(int) $entry['split_id']] = $entry;
        }
        if (! $sum->isEqualTo((string) $settlement->amount_due)
            || ! $sum->isEqualTo((string) $basis->team_remaining)) throw new ConflictHttpException(__('lang.scope_preview_changed'));

        return $result;
    }

    public function validOrigin(object $basis): bool
    {
        if ($basis->migration_run_id !== null || $basis->previous_basis_id !== null || (int) $basis->version !== 1) return false;
        $evidence = json_decode((string) $basis->source_evidence, true);
        if (! is_array($evidence) || ($evidence['origin'] ?? null) !== 'split_closure'
            || ! is_array($evidence['splits'] ?? null) || $evidence['splits'] === []) return false;
        $settlement = DB::table('team_member_settlements')->where('id', $basis->settlement_id)->lockForUpdate()->first();
        $splits = DB::table('team_transaction_splits')->where('team_member_settlement_id', $basis->settlement_id)
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if (! $settlement || (int) $settlement->finance_scope_id !== (int) $basis->team_scope_id
            || $splits->count() !== count($evidence['splits'])) return false;
        $teamTotal = BigDecimal::zero();
        $personalTotal = BigDecimal::zero();
        $seen = [];
        foreach ($evidence['splits'] as $entry) {
            if (! is_array($entry) || ! isset($entry['split_id'], $entry['team_amount'])
                || ! array_key_exists('personal_amount', $entry)
                || isset($seen[$entry['split_id']])) return false;
            $seen[$entry['split_id']] = true;
            $split = $splits->get($entry['split_id']);
            if (! $split || $split->status !== 'included' || (int) $split->finance_scope_id !== (int) $basis->team_scope_id
                || (int) $split->member_user_id !== (int) $settlement->member_user_id
                || ! BigDecimal::of((string) $split->amount)->isEqualTo((string) $entry['team_amount'])) return false;
            if ((int) ($entry['currency_generation'] ?? 1) !== (int) ($split->currency_generation ?? 1)) return false;
            $origin = app(TeamSplitBasisWriter::class)->current($split);
            if (($entry['basis_id'] ?? null) !== ($origin ? (int) $origin->id : null)) return false;
            if ($origin) {
                $run = $origin ? DB::table('migration_runs')->where('id', $origin->migration_run_id)->lockForUpdate()->first() : null;
                if (! $origin || ! $run || $run->status !== 'published' || (int) $origin->split_id !== (int) $split->id
                    || (int) $origin->team_scope_id !== (int) $basis->team_scope_id
                    || (int) $origin->personal_scope_id !== (int) $basis->personal_scope_id
                    || $origin->team_currency !== $basis->team_currency || $origin->personal_currency !== $basis->personal_currency
                    || ! BigDecimal::of((string) $origin->team_amount)->isEqualTo((string) $entry['team_amount'])
                    || ! BigDecimal::of((string) $origin->personal_amount)->isEqualTo((string) $entry['personal_amount'])) return false;
            } elseif ($entry['personal_amount'] === null) {
                if ($basis->team_currency === $basis->personal_currency) return false;
            } elseif ($basis->team_currency !== $basis->personal_currency
                || ! BigDecimal::of((string) $entry['team_amount'])->isEqualTo((string) $entry['personal_amount'])) return false;
            $teamTotal = $teamTotal->plus((string) $entry['team_amount']);
            if ($entry['personal_amount'] === null) $personalTotal = null;
            elseif ($personalTotal !== null) $personalTotal = $personalTotal->plus((string) $entry['personal_amount']);
        }

        return $teamTotal->isEqualTo((string) $settlement->amount_due)
            && $basis->source_currency === $basis->team_currency
            && $teamTotal->isEqualTo((string) $basis->source_remaining)
            && $teamTotal->isEqualTo((string) $basis->team_remaining)
            && ($personalTotal === null ? $basis->personal_remaining === null
                : ($basis->personal_remaining !== null && $personalTotal->isEqualTo((string) $basis->personal_remaining)));
    }

    public function close(FinanceScope $team, object $settlement, Collection $splits, int $actorId): void
    {
        $entries = [];
        $teamTotal = BigDecimal::zero();
        $personalTotal = BigDecimal::zero();
        $personal = FinanceScope::withTrashed()->where('type', 'personal')->where('owner_user_id', $settlement->member_user_id)
            ->orderBy('id')->lockForUpdate()->limit(2)->get();
        if ($personal->count() > 1) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        $scope = $personal->first();
        $hasBasis = false;
        foreach ($splits as $split) {
            $basis = app(TeamSplitBasisWriter::class)->current($split);
            $teamAmount = (string) $split->amount;
            $personalAmount = $teamAmount;
            if ($basis) {
                $hasBasis = true;
                $run = DB::table('migration_runs')->where('id', $basis->migration_run_id)->lockForUpdate()->first();
                if (! $scope || $scope->trashed() || $scope->status !== 'active' || ! $run || $run->status !== 'published'
                    || (int) $basis->team_scope_id !== (int) $team->id || (int) $basis->personal_scope_id !== (int) $scope->id
                    || $basis->team_currency !== $team->currency_code || $basis->personal_currency !== $scope->currency_code
                    || ! BigDecimal::of((string) $basis->team_amount)->isEqualTo($teamAmount)) {
                    throw new ConflictHttpException(__('lang.scope_preview_changed'));
                }
                $personalAmount = (string) $basis->personal_amount;
            } elseif ($scope && $scope->currency_code !== $team->currency_code) {
                $hasBasis = true;
                $personalAmount = null;
            }
            $entries[] = ['split_id' => (int) $split->id, 'basis_id' => $basis ? (int) $basis->id : null,
                'currency_generation' => (int) ($split->currency_generation ?? 1),
                'team_amount' => $teamAmount, 'personal_amount' => $personalAmount];
            $teamTotal = $teamTotal->plus($teamAmount);
            if ($personalAmount === null) $personalTotal = null;
            elseif ($personalTotal !== null) $personalTotal = $personalTotal->plus($personalAmount);
        }
        if (! $hasBasis) return;
        if (! $scope || ! $teamTotal->isEqualTo((string) $settlement->amount_due)) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        app(CurrencyStoredBasisVerifier::class)->insert('team_settlement_currency_bases', [
            'settlement_id' => $settlement->id, 'version' => 1, 'previous_basis_id' => null,
            'team_scope_id' => $team->id, 'personal_scope_id' => $scope->id,
            'source_currency' => $team->currency_code, 'source_remaining' => (string) $teamTotal->toScale(18),
            'team_currency' => $team->currency_code, 'team_remaining' => (string) $teamTotal->toScale(3),
            'personal_currency' => $scope->currency_code,
            'personal_remaining' => $personalTotal === null ? null : (string) $personalTotal->toScale(3),
            'migration_run_id' => null, 'created_by_user_id' => $actorId,
            'source_evidence' => json_encode(['origin' => 'split_closure', 'splits' => $entries,
                'known_payments' => [], 'pending_allocations' => []], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
