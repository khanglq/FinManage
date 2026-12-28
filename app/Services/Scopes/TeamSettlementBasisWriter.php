<?php

namespace App\Services\Scopes;

use App\Models\FinanceScope;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Internal publisher helper; the caller authorizes and fences every dependent scope. */
final class TeamSettlementBasisWriter
{
    public function createLegacy(int $settlementId, FinanceScope $team, ?FinanceScope $personal, int $runId): int
    {
        if (DB::transactionLevel() < 1) throw new LogicException('Basis creation requires a transaction.');
        // The publisher locks all scope IDs in ascending order before calling this helper.
        $ids = [(int) $team->id];
        if ($personal) $ids[] = (int) $personal->id;
        sort($ids, SORT_NUMERIC);
        foreach ($ids as $id) {
            if (! DB::table('finance_scopes')->where('id', $id)->lockForUpdate()->first(['id'])) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
        }
        if (! $personal) {
            $settlement = DB::table('team_member_settlements')->where('id', $settlementId)->lockForUpdate()->first();
            if (! $settlement || (int) $settlement->finance_scope_id !== (int) $team->id) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            User::query()->whereKey($settlement->member_user_id)->lockForUpdate()->firstOrFail();
        }
        $run = DB::table('migration_runs')->where('id', $runId)->lockForUpdate()->first();
        if (! $run || $run->run_type !== 'currency_change' || $run->status !== 'applying'
            || ! in_array((int) $run->scope_id, $ids, true)
            || ! $run->started_by_user_id) {
            throw new LogicException('Basis creation requires its authorized currency run.');
        }
        $team = FinanceScope::query()->lockForUpdate()->findOrFail($team->id);
        $personal = $personal ? FinanceScope::query()->lockForUpdate()->findOrFail($personal->id) : null;
        $actor = User::query()->findOrFail($run->started_by_user_id);
        $changedScope = (int) $run->scope_id === (int) $team->id ? $team : $personal;
        if ($changedScope->type === \App\Enums\FinanceScopeType::Personal) {
            app(ScopeCurrentAccess::class)->assertPersonalOwner($changedScope, $actor);
        } else {
            app(ScopeCurrentAccess::class)->assertScopedPreviewAccess($changedScope, $actor);
        }
        app(TimezoneChangePreview::class)->assertAuthorized($changedScope, $actor);
        $data = app(LegacyTeamSettlementBasis::class)->reconstruct($settlementId, $team, $personal, current: true);
        $evidence = $data['source_evidence'];
        $reservations = $this->legacyReservations($data);
        $previous = DB::table('team_settlement_currency_bases')->where('settlement_id', $settlementId)
            ->where('migration_run_id', $runId)->whereNull('previous_basis_id')->lockForUpdate()->get();
        if ($previous->count() > 1) throw new LogicException('Duplicate basis for currency run.');
        if ($previous->count() === 1) {
            $row = $previous->first();
            $stored = json_decode((string) $row->source_evidence, true, flags: JSON_THROW_ON_ERROR);
            if ($this->canonical($stored) !== $this->canonical($evidence)
                || (int) $row->team_scope_id !== $data['team_scope_id']
                || (int) $row->personal_scope_id !== $data['personal_scope_id']
                || (int) $row->created_by_user_id !== (int) $run->started_by_user_id
                || $row->source_currency !== $data['source_currency']
                || $row->team_currency !== $data['team_currency']
                || $row->personal_currency !== $data['personal_currency']
                || $row->source_remaining !== $data['source_remaining']
                || ! BigDecimal::of((string) $row->team_remaining)->isEqualTo($data['team_remaining'])
                || ($data['personal_remaining'] === null ? $row->personal_remaining !== null
                    : ($row->personal_remaining === null || ! BigDecimal::of((string) $row->personal_remaining)->isEqualTo($data['personal_remaining'])))) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $this->assertLegacyReservations((int) $row->id, $reservations);
            return (int) $row->id;
        }
        $version = ((int) DB::table('team_settlement_currency_bases')->where('settlement_id', $settlementId)->max('version')) + 1;
        $data['version'] = $version;
        $data['migration_run_id'] = $runId;
        $data['created_by_user_id'] = (int) $run->started_by_user_id;
        $data['source_evidence'] = json_encode($evidence, JSON_THROW_ON_ERROR);
        $data['created_at'] = now();
        $data['updated_at'] = now();

        $basisId = (int) app(CurrencyStoredBasisVerifier::class)->insert('team_settlement_currency_bases', $data);
        foreach ($reservations as $reservation) {
            app(CurrencyStoredBasisVerifier::class)->insert('team_settlement_currency_allocations', [
                ...$reservation, 'basis_id' => $basisId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $basisId;
    }

    private function legacyReservations(array $basis): array
    {
        $exact = app(\App\Services\Finance\ExactObligationAmount::class);
        $cumulative = BigRational::zero();
        $rows = [];
        foreach ($basis['source_evidence']['payments'] as $payment) {
            if ($payment['status'] !== 'pending_confirmation') continue;
            $amount = $exact->parse((string) $payment['amount']);
            if ($amount->isZero()) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            $before = $exact->format($cumulative);
            $after = $exact->format($cumulative->plus($amount));
            $teamAmount = app(\App\Services\Finance\CumulativeSettlementAllocation::class)->allocate(
                $basis['source_remaining'], $basis['team_remaining'], $before, $exact->format($amount), $basis['team_currency']
            )['payment'];
            $personalAmount = app(\App\Services\Finance\CumulativeSettlementAllocation::class)->allocate(
                $basis['source_remaining'], $basis['personal_remaining'], $before, $exact->format($amount), $basis['personal_currency']
            )['payment'];
            if (! BigDecimal::of($teamAmount)->isEqualTo((string) $payment['amount'])
                || ! BigDecimal::of($personalAmount)->isEqualTo((string) $payment['amount'])) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $rows[] = ['payment_id' => (int) $payment['id'], 'source_paid_before' => $before, 'source_paid_after' => $after,
                'team_amount' => $teamAmount, 'personal_amount' => $personalAmount];
            $cumulative = $cumulative->plus($amount);
        }

        return $rows;
    }

    private function assertLegacyReservations(int $basisId, array $expected): void
    {
        $actual = DB::table('team_settlement_currency_allocations')->where('basis_id', $basisId)
            ->orderBy('payment_id')->lockForUpdate()->get()->keyBy('payment_id');
        if ($actual->count() !== count($expected)) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        foreach ($expected as $row) {
            $saved = $actual->get($row['payment_id']);
            if (! $saved || $saved->source_paid_before !== $row['source_paid_before']
                || $saved->source_paid_after !== $row['source_paid_after']
                || ! BigDecimal::of((string) $saved->team_amount)->isEqualTo($row['team_amount'])
                || ! BigDecimal::of((string) $saved->personal_amount)->isEqualTo($row['personal_amount'])) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
        }
    }

    /**
     * Stages a following basis inside an already fenced currency-change transaction.
     * Rows with payments require the full payment integration in a later step.
     */
    public function createNext(int $previousId, int $runId): int
    {
        if (DB::transactionLevel() < 1) throw new LogicException('Basis creation requires a transaction.');
        $hint = DB::table('team_settlement_currency_bases')->where('id', $previousId)->first();
        if (! $hint) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        if (! $hint->personal_scope_id) return $this->createNextTeamOnly($hint, $runId);
        $ids = [(int) $hint->team_scope_id, (int) $hint->personal_scope_id];
        sort($ids, SORT_NUMERIC);
        foreach ($ids as $id) {
            if (! DB::table('finance_scopes')->where('id', $id)->lockForUpdate()->first(['id'])) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
        }
        $run = DB::table('migration_runs')->where('id', $runId)->lockForUpdate()->first();
        $old = DB::table('team_settlement_currency_bases')->where('id', $previousId)->lockForUpdate()->first();
        if (! $old || (int) $old->team_scope_id !== (int) $hint->team_scope_id
            || (int) $old->personal_scope_id !== (int) $hint->personal_scope_id
            || ! $run || $run->run_type !== 'currency_change' || $run->status !== 'applying'
            || ! in_array((int) $run->scope_id, $ids, true) || ! $run->started_by_user_id) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $previousRun = DB::table('migration_runs')->where('id', $old->migration_run_id)->lockForUpdate()->first();
        if (! ($previousRun && ($previousRun->status === 'published'
            || ((int) $previousRun->id === $runId && $previousRun->status === 'applying')))
            && ! app(TeamSplitSettlementBasis::class)->validOrigin($old)) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $team = FinanceScope::query()->lockForUpdate()->findOrFail($old->team_scope_id);
        $personal = FinanceScope::query()->lockForUpdate()->findOrFail($old->personal_scope_id);
        $changed = (int) $run->scope_id === (int) $team->id ? $team : $personal;
        $actor = User::query()->findOrFail($run->started_by_user_id);
        if ($changed->type === \App\Enums\FinanceScopeType::Personal) {
            app(ScopeCurrentAccess::class)->assertPersonalOwner($changed, $actor);
        } else {
            app(ScopeCurrentAccess::class)->assertScopedPreviewAccess($changed, $actor);
        }
        app(TimezoneChangePreview::class)->assertAuthorized($changed, $actor);
        $settlement = DB::table('team_member_settlements')->where('id', $old->settlement_id)->lockForUpdate()->first();
        if (! $settlement || (int) $settlement->finance_scope_id !== (int) $team->id
            || (int) $settlement->member_user_id !== (int) $personal->owner_user_id
            || $team->currency_code !== $old->team_currency || $personal->currency_code !== $old->personal_currency) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $options = json_decode((string) $run->options, true, flags: JSON_THROW_ON_ERROR);
        $side = (int) $changed->id === (int) $team->id ? 'team' : 'personal';
        if (! is_array($options) || ($options['from'] ?? null) !== $old->{$side.'_currency'}
            || ! is_string($options['to'] ?? null) || ! is_string($options['rate'] ?? null)) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }

        $hasManualPayments = DB::table('team_settlement_manual_rates as manual')
            ->join('team_settlement_payments as payment', 'payment.id', '=', 'manual.payment_id')
            ->where('payment.settlement_id', $settlement->id)->lockForUpdate()->exists();
        if ($settlement->status === 'paid' && $hasManualPayments) {
            return $this->stagePaidManualBasis($old, $settlement, $team, $actor, $runId, $side, $options);
        }
        $oldEvidence = json_decode((string) $old->source_evidence, true);
        if ($hasManualPayments && (! empty($oldEvidence['payment_components']) || $old->personal_remaining === null
            || app(ManualSettlementAllocation::class)->hasUntrackedAdjustments($old))) {
            return $this->stageRemainingManualBasis($old, $settlement, $team, $actor, $runId, $side, $options);
        }

        if ($old->personal_remaining === null) {
            if ($side !== 'personal' || DB::table('team_settlement_payments')->where('settlement_id', $old->settlement_id)
                ->lockForUpdate()->exists()) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            $due = BigDecimal::of((string) $settlement->amount_due);
            foreach (DB::table('settlement_adjustments')->where('team_member_settlement_id', $settlement->id)
                ->orderBy('id')->lockForUpdate()->get(['amount']) as $adjustment) $due = $due->plus((string) $adjustment->amount);
            if (! BigDecimal::of((string) $settlement->amount_paid)->isZero()
                || ! $due->isEqualTo((string) $old->team_remaining)) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            $latest = DB::table('team_settlement_currency_bases')->where('settlement_id', $old->settlement_id)
                ->orderByDesc('version')->lockForUpdate()->first();
            if ((int) $latest?->id !== $previousId) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            $components = app(TeamSplitSettlementBasis::class)->unpricedComponents($old);
            $known = [];
            foreach ($components as $id => $component) {
                if ($component['personal_amount'] !== null) $known[$id] = (string) $component['personal_amount'];
            }
            $converted = app(\App\Services\Finance\CurrencyAllocation::class)->allocate($known, $options['rate'], $options['to']);
            $personalTotal = BigDecimal::zero();
            foreach ($components as $id => &$component) {
                if ($component['personal_amount'] !== null) $component['personal_amount'] = $converted[$id];
                elseif ($options['to'] === $old->team_currency) $component['personal_amount'] = (string) $component['team_amount'];
                if ($component['personal_amount'] === null) $personalTotal = null;
                elseif ($personalTotal !== null) $personalTotal = $personalTotal->plus((string) $component['personal_amount']);
            }
            unset($component);
            $personalRemaining = $personalTotal === null ? null : (string) $personalTotal->toScale(3);
            return app(CurrencyStoredBasisVerifier::class)->insert('team_settlement_currency_bases', [
                'settlement_id' => $old->settlement_id, 'version' => (int) $old->version + 1,
                'previous_basis_id' => $previousId, 'team_scope_id' => $team->id, 'personal_scope_id' => $personal->id,
                'source_currency' => $old->source_currency, 'source_remaining' => $old->source_remaining,
                'team_currency' => $old->team_currency, 'team_remaining' => $old->team_remaining,
                'personal_currency' => $options['to'], 'personal_remaining' => $personalRemaining,
                'migration_run_id' => $runId, 'created_by_user_id' => $actor->id,
                'source_evidence' => json_encode(['previous_basis_id' => $previousId, 'personal_before' => null,
                    'components' => array_values($components),
                    'known_payments' => [], 'pending_allocations' => [], 'from' => $options['from'],
                    'to' => $options['to'], 'rate' => $options['rate']], JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $proof = json_decode((string) $old->source_evidence, true, flags: JSON_THROW_ON_ERROR);
        $known = [];
        foreach (($proof['known_payments'] ?? $proof['payments'] ?? []) as $saved) {
            if (! isset($saved['id'], $saved['status'])) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            $known[(int) $saved['id']] = $saved['status'];
        }
        $payments = DB::table('team_settlement_payments')->where('settlement_id', $old->settlement_id)
            ->orderBy('id')->lockForUpdate()->get();
        $records = [];
        $knownNext = [];
        $confirmedTotal = BigDecimal::zero();
        $newConfirmed = BigDecimal::zero();
        foreach ($payments as $payment) {
            if ((int) $payment->finance_scope_id !== (int) $team->id
                || (int) $payment->member_user_id !== (int) $personal->owner_user_id
                || ! in_array($payment->status, ['confirmed', 'pending_confirmation', 'rejected'], true)) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $knownNext[] = ['id' => (int) $payment->id, 'status' => $payment->status];
            if ($payment->status === 'confirmed') $confirmedTotal = $confirmedTotal->plus((string) $payment->amount);
            $isKnown = array_key_exists((int) $payment->id, $known);
            $wasPending = $isKnown && $known[(int) $payment->id] === 'pending_confirmation';
            if ($isKnown && ! $wasPending && $known[(int) $payment->id] !== $payment->status) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $operation = DB::table('finance_operations')->where('id', $payment->finance_operation_id)->lockForUpdate()->first();
            $links = DB::table('finance_operation_transactions')->where('finance_operation_id', $payment->finance_operation_id)
                ->orderBy('id')->lockForUpdate()->get();
            $roles = $links->keyBy('role');
            $transactionIds = [(int) $payment->team_payment_transaction_id, (int) $payment->personal_transaction_id];
            $transactions = DB::table('transactions')->whereIn('id', $transactionIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $teamLeg = $transactions->get($transactionIds[0]);
            $personalLeg = $transactions->get($transactionIds[1]);
            $teamStatus = match ($payment->status) {
                'confirmed' => 'settled',
                'rejected' => 'rejected',
                default => 'pending_confirmation',
            };
            if (! $operation || $operation->type !== 'team_settlement_payment'
                || $operation->status !== $payment->status || $links->count() !== 2 || $roles->count() !== 2
                || (int) $operation->initiated_by_user_id !== (int) $payment->member_user_id
                || (int) $payment->initiated_by_user_id !== (int) $payment->member_user_id
                || (int) ($roles->get('team_inflow')?->transaction_id ?? 0) !== $transactionIds[0]
                || (int) ($roles->get('personal_outflow')?->transaction_id ?? 0) !== $transactionIds[1]
                || ! $teamLeg || ! $personalLeg || (int) $teamLeg->finance_scope_id !== (int) $team->id
                || (int) $personalLeg->finance_scope_id !== (int) $personal->id
                || $teamLeg->type !== 'income' || $teamLeg->status !== $teamStatus
                || $personalLeg->type !== 'expense' || $personalLeg->status !== 'settled'
                || (int) $teamLeg->created_by_user_id !== (int) $payment->member_user_id
                || (int) $personalLeg->created_by_user_id !== (int) $payment->member_user_id
                || $teamLeg->currency_snapshot !== $old->team_currency
                || $personalLeg->currency_snapshot !== $old->personal_currency
                || ! BigDecimal::of((string) $payment->amount)->isEqualTo((string) $teamLeg->amount)) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            if ($isKnown) unset($known[(int) $payment->id]);
            if ($isKnown && ! $wasPending) continue;
            $allocation = DB::table('team_settlement_currency_allocations')->where('payment_id', $payment->id)
                ->where('basis_id', $previousId)->lockForUpdate()->first();
            if (! $allocation || ! BigDecimal::of((string) $teamLeg->amount)->isEqualTo((string) $allocation->team_amount)
                || ! BigDecimal::of((string) $personalLeg->amount)->isEqualTo((string) $allocation->personal_amount)) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            if ($payment->status === 'confirmed') $newConfirmed = $newConfirmed->plus((string) $payment->amount);
            $records[] = ['id' => (int) $payment->id, 'status' => $payment->status,
                'source_paid_before' => $allocation->source_paid_before, 'source_paid_after' => $allocation->source_paid_after,
                'team_amount' => (string) $allocation->team_amount, 'personal_amount' => (string) $allocation->personal_amount];
        }
        $effectiveDue = BigDecimal::of((string) $settlement->amount_due);
        $adjustments = DB::table('settlement_adjustments')->where('team_member_settlement_id', $settlement->id)
            ->orderBy('id')->lockForUpdate()->get(['id', 'amount']);
        foreach ($adjustments as $adjustment) $effectiveDue = $effectiveDue->plus((string) $adjustment->amount);
        $difference = $effectiveDue->minus($confirmedTotal)
            ->minus(BigDecimal::of((string) $old->team_remaining)->minus($newConfirmed));
        if ($known !== [] || ! $confirmedTotal->isEqualTo((string) $settlement->amount_paid)
            || $difference->isNegative()) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $newAdjustments = [];
        if (! $difference->isZero()) {
            $tracked = DB::table('migration_items as item')->join('migration_runs as run', 'run.id', '=', 'item.migration_run_id')
                ->where('run.scope_id', $team->id)->where('run.run_type', 'currency_change')
                ->where('run.status', 'published')->where('item.source_table', 'settlement_adjustments')
                ->where('item.status', 'applied')->pluck('item.source_key')->map(fn ($id): int => (int) $id)->all();
            $origin = $old;
            while ($origin) {
                $originProof = json_decode((string) $origin->source_evidence, true);
                foreach (($originProof['adjustments'] ?? []) as $savedAdjustment) {
                    if (isset($savedAdjustment['id'])) $tracked[] = (int) $savedAdjustment['id'];
                }
                foreach (($originProof['post_adjustments'] ?? []) as $savedAdjustment) {
                    if (isset($savedAdjustment['id'])) $tracked[] = (int) $savedAdjustment['id'];
                }
                $origin = $origin->previous_basis_id
                    ? DB::table('team_settlement_currency_bases')->where('id', $origin->previous_basis_id)->lockForUpdate()->first()
                    : null;
            }
            $sum = BigDecimal::zero();
            foreach ($adjustments as $adjustment) {
                if (in_array((int) $adjustment->id, $tracked, true)) continue;
                $value = BigDecimal::of((string) $adjustment->amount);
                if (! $value->isPositive()) throw new ConflictHttpException(__('lang.scope_preview_changed'));
                $sum = $sum->plus($value);
                $newAdjustments[] = ['id' => (int) $adjustment->id, 'amount' => (string) $adjustment->amount];
            }
            if (! $sum->isEqualTo($difference)) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $carry = [];
        foreach (($proof['pending_allocations'] ?? []) as $item) {
            if (! is_array($item) || ! isset($item['payment_id']) || isset($carry[$item['payment_id']])) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $carry[$item['payment_id']] = $item;
        }
        $next = app(\App\Services\Finance\RecordedSettlementRebase::class)->rebase([
            'source_currency' => $old->source_currency, 'source_remaining' => $old->source_remaining,
            'team_currency' => $old->team_currency, 'team_remaining' => (string) $old->team_remaining,
            'personal_currency' => $old->personal_currency, 'personal_remaining' => (string) $old->personal_remaining,
        ], $records, $side, $options['to'], $options['rate'], $carry);
        $reservations = $this->transitionReservations($next, $records, $side);
        $next['source_evidence'] = ['previous_basis_id' => $previousId, 'payments' => $records,
            'known_payments' => $knownNext, 'pending_allocations' => $reservations,
            'from' => $options['from'], 'to' => $options['to'], 'rate' => $options['rate']];
        if ($newAdjustments !== []) {
            if ($side !== 'personal' || $reservations !== []) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            $components = [[
                'key' => 'basis:'.$previousId, 'team_amount' => $next['team_remaining'],
                'personal_amount' => $next['personal_remaining'],
            ]];
            $personalTotal = BigDecimal::of((string) $next['personal_remaining']);
            $allKnown = true;
            foreach ($newAdjustments as $adjustment) {
                $knownAmount = $options['to'] === $old->team_currency ? $adjustment['amount'] : null;
                $components[] = ['key' => 'adjustment:'.$adjustment['id'], 'team_amount' => $adjustment['amount'],
                    'personal_amount' => $knownAmount];
                if ($knownAmount === null) $allKnown = false;
                else $personalTotal = $personalTotal->plus($knownAmount);
            }
            $next['team_remaining'] = (string) BigDecimal::of((string) $next['team_remaining'])->plus($difference)->toScale(3);
            $next['personal_remaining'] = $allKnown ? (string) $personalTotal->toScale(3) : null;
            $next['source_evidence']['post_adjustments'] = $newAdjustments;
            $next['source_evidence']['tracked_adjustment_ids'] = array_values(array_unique([
                ...$tracked, ...array_column($newAdjustments, 'id'),
            ]));
            $next['source_evidence']['payment_components'] = $components;
        }
        $previous = DB::table('team_settlement_currency_bases')->where('settlement_id', $old->settlement_id)
            ->where('previous_basis_id', $previousId)->where('migration_run_id', $runId)->lockForUpdate()->get();
        if ($previous->count() > 1) throw new LogicException('Duplicate basis transition.');
        if ($previous->count() === 1) {
            $saved = $previous->first();
            $proof = json_decode((string) $saved->source_evidence, true, flags: JSON_THROW_ON_ERROR);
            if ((int) $saved->created_by_user_id !== (int) $run->started_by_user_id
                || $this->canonical($proof) !== $this->canonical($next['source_evidence'])
                || $saved->source_remaining !== $next['source_remaining']
                || $saved->team_currency !== $next['team_currency'] || $saved->personal_currency !== $next['personal_currency']
                || ! BigDecimal::of((string) $saved->team_remaining)->isEqualTo($next['team_remaining'])
                || ! BigDecimal::of((string) $saved->personal_remaining)->isEqualTo($next['personal_remaining'])) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $this->assertLegacyReservations((int) $saved->id, $reservations);
            return (int) $saved->id;
        }
        $latest = DB::table('team_settlement_currency_bases')->where('settlement_id', $old->settlement_id)
            ->orderByDesc('version')->lockForUpdate()->first();
        if ((int) $latest?->id !== $previousId) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        $newId = (int) app(CurrencyStoredBasisVerifier::class)->insert('team_settlement_currency_bases', [
            'settlement_id' => $old->settlement_id, 'version' => (int) $old->version + 1,
            'previous_basis_id' => $previousId, 'team_scope_id' => $team->id, 'personal_scope_id' => $personal->id,
            'source_currency' => $next['source_currency'], 'source_remaining' => $next['source_remaining'],
            'team_currency' => $next['team_currency'], 'team_remaining' => $next['team_remaining'],
            'personal_currency' => $next['personal_currency'], 'personal_remaining' => $next['personal_remaining'],
            'migration_run_id' => $runId, 'created_by_user_id' => $actor->id,
            'source_evidence' => json_encode($next['source_evidence'], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($reservations as $reservation) {
            app(CurrencyStoredBasisVerifier::class)->insert('team_settlement_currency_allocations', [
                ...$reservation, 'basis_id' => $newId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $newId;
    }

    /** A fully reconciled debt has no remaining amount to allocate in a later currency. */
    private function stagePaidManualBasis(object $old, object $settlement, FinanceScope $team, User $actor,
        int $runId, string $side, array $options): int
    {
        $inspection = app(TeamObligationCurrencyInspector::class)->inspect($team, $old->team_currency, current: true);
        if (collect($inspection['issues'])->contains(fn (array $issue): bool =>
            (int) ($issue['settlement_id'] ?? 0) === (int) $settlement->id)) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $due = BigDecimal::of((string) $settlement->amount_due);
        foreach (DB::table('settlement_adjustments')->where('team_member_settlement_id', $settlement->id)
            ->orderBy('id')->lockForUpdate()->get(['amount']) as $adjustment) {
            $due = $due->plus((string) $adjustment->amount);
        }
        $payments = DB::table('team_settlement_payments')->where('settlement_id', $settlement->id)
            ->orderBy('id')->lockForUpdate()->get();
        $paid = BigDecimal::zero();
        $known = [];
        foreach ($payments as $payment) {
            if ($payment->status === 'pending_confirmation') throw new ConflictHttpException(__('lang.scope_preview_changed'));
            if ($payment->status === 'confirmed') $paid = $paid->plus((string) $payment->amount);
            $known[] = ['id' => (int) $payment->id, 'status' => $payment->status];
        }
        if ($due->isNegative() || ! $due->isEqualTo((string) $settlement->amount_paid)
            || ! $paid->isEqualTo($due)) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        $proof = ['previous_basis_id' => (int) $old->id, 'payments' => [], 'known_payments' => $known,
            'pending_allocations' => [], 'from' => $options['from'], 'to' => $options['to'],
            'rate' => $options['rate'], 'fully_paid' => true];
        return $this->storeManualBasis($old, [
            'settlement_id' => $settlement->id, 'version' => (int) $old->version + 1,
            'previous_basis_id' => $old->id, 'team_scope_id' => $old->team_scope_id,
            'personal_scope_id' => $old->personal_scope_id, 'source_currency' => $old->source_currency,
            'source_remaining' => '0', 'team_currency' => $side === 'team' ? $options['to'] : $old->team_currency,
            'team_remaining' => '0', 'personal_currency' => $side === 'personal' ? $options['to'] : $old->personal_currency,
            'personal_remaining' => '0', 'migration_run_id' => $runId, 'created_by_user_id' => $actor->id,
            'source_evidence' => json_encode($proof, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Preserve separately priced outstanding components through a subsequent scope conversion. */
    private function stageRemainingManualBasis(object $old, object $settlement, FinanceScope $team, User $actor,
        int $runId, string $side, array $options): int
    {
        $inspection = app(TeamObligationCurrencyInspector::class)->inspect($team, $old->team_currency, current: true);
        if (collect($inspection['issues'])->contains(fn (array $issue): bool =>
            (int) ($issue['settlement_id'] ?? 0) === (int) $settlement->id)) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $components = app(ManualSettlementAllocation::class)->remainingComponents($old);
        $due = BigDecimal::of((string) $settlement->amount_due);
        $adjustments = app(CurrencyChangeRows::class)->query($team, 'settlement_adjustments')->orderBy('id')->lockForUpdate()->get();
        foreach ($adjustments->where('team_member_settlement_id', $settlement->id) as $adjustment) {
            $due = $due->plus((string) $adjustment->amount);
        }
        $payments = DB::table('team_settlement_payments')->where('settlement_id', $settlement->id)
            ->orderBy('id')->lockForUpdate()->get();
        $pending = $payments->where('status', 'pending_confirmation')->keyBy('id');
        $reserved = [];
        foreach ($components as $component) {
            if (! isset($component['reserved_payment_id'])) continue;
            $id = (int) $component['reserved_payment_id'];
            if (! $pending->has($id)) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            $reserved[$id] = ($reserved[$id] ?? BigDecimal::zero())->plus((string) $component['team_amount']);
        }
        foreach ($pending as $payment) {
            if (! isset($reserved[(int) $payment->id]) || ! $reserved[(int) $payment->id]->isEqualTo((string) $payment->amount)) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
        }
        $teamTotal = BigDecimal::zero();
        foreach ($components as $component) $teamTotal = $teamTotal->plus((string) $component['team_amount']);
        if (! $teamTotal->isEqualTo($due->minus((string) $settlement->amount_paid))) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $newTeamTotal = (string) $teamTotal;
        if ($side === 'team') {
            $splits = app(CurrencyChangeRows::class)->query($team, 'team_transaction_splits')->orderBy('id')->lockForUpdate()->get()
                ->map(fn ($row): array => ['id' => (int) $row->id, 'transaction_id' => (int) $row->transaction_id,
                    'settlement_id' => $row->team_member_settlement_id === null ? null : (int) $row->team_member_settlement_id,
                    'amount' => (string) $row->amount, 'status' => $row->status])->all();
            $adjustmentRows = $adjustments->map(fn ($row): array => ['id' => (int) $row->id,
                'settlement_id' => (int) $row->team_member_settlement_id, 'amount' => (string) $row->amount])->all();
            $projection = app(\App\Services\Finance\TeamSplitCurrencyProjection::class)
                ->project($splits, $options['rate'], $options['to'], $adjustmentRows, $inspection['closed_history']);
            $rows = $payments->map(fn ($row): array => ['id' => (int) $row->id,
                'status' => $row->status, 'amount' => (string) $row->amount])->all();
            $allocation = app(\App\Services\Finance\SettlementCurrencyAllocation::class)->allocate(
                (string) $due, $projection['settlement_effective_due'][(int) $settlement->id], $rows, $options['to'],
                allowVerifiedZero: true);
            $newTeamTotal = $allocation['remaining'];
            $before = BigDecimal::zero();
            foreach ($components as &$component) {
                $part = (string) $component['team_amount'];
                $component['team_amount'] = BigDecimal::of($part)->isZero() ? '0.000'
                    : app(\App\Services\Finance\CumulativeSettlementAllocation::class)->allocate(
                        (string) $teamTotal, $newTeamTotal, (string) $before, $part, $options['to'])['payment'];
                $before = $before->plus($part);
                if ($component['personal_amount'] === null && $options['to'] === $old->personal_currency) {
                    $component['personal_amount'] = $component['team_amount'];
                }
            }
            unset($component);
        } else {
            $known = [];
            $keys = array_keys($components);
            foreach ($keys as $i => $key) if ($components[$key]['personal_amount'] !== null) {
                $known[$i + 1] = (string) $components[$key]['personal_amount'];
            }
            $converted = app(\App\Services\Finance\CurrencyAllocation::class)->allocate($known, $options['rate'], $options['to']);
            foreach ($keys as $i => $key) {
                if ($components[$key]['personal_amount'] !== null) $components[$key]['personal_amount'] = $converted[$i + 1];
                elseif ($options['to'] === $old->team_currency) $components[$key]['personal_amount'] = $components[$key]['team_amount'];
            }
        }
        $personalTotal = BigDecimal::zero();
        foreach ($components as $component) {
            if ($component['personal_amount'] === null) { $personalTotal = null; break; }
            $personalTotal = $personalTotal->plus((string) $component['personal_amount']);
        }
        $teamCurrency = $side === 'team' ? $options['to'] : $old->team_currency;
        $paymentProjections = [];
        foreach ($pending as $payment) {
            $teamAmount = BigDecimal::zero();
            foreach ($components as $component) {
                if ((int) ($component['reserved_payment_id'] ?? 0) === (int) $payment->id) {
                    $teamAmount = $teamAmount->plus((string) $component['team_amount']);
                }
            }
            $personal = DB::table('transactions')->where('id', $payment->personal_transaction_id)->lockForUpdate()->first();
            if (! $personal) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            $personalAmount = $side === 'personal'
                ? app(\App\Services\Finance\CurrencyConversionMath::class)->convert((string) $personal->amount, $options['rate'], $options['to'])
                : (string) $personal->amount;
            $paymentProjections[] = ['payment_id' => (int) $payment->id,
                'team_amount' => (string) $teamAmount->toScale(3), 'personal_amount' => $personalAmount];
        }
        $proof = ['previous_basis_id' => (int) $old->id, 'payments' => [],
            'known_payments' => $payments->map(fn ($p): array => ['id' => (int) $p->id, 'status' => $p->status])->all(),
            'pending_allocations' => [], 'from' => $options['from'], 'to' => $options['to'], 'rate' => $options['rate'],
            'component_payment_projections' => $paymentProjections,
            'tracked_adjustment_ids' => $adjustments->where('team_member_settlement_id', $settlement->id)->pluck('id')->all(),
            'payment_components' => array_values($components)];
        return $this->storeManualBasis($old, [
            'settlement_id' => $settlement->id, 'version' => (int) $old->version + 1,
            'previous_basis_id' => $old->id, 'team_scope_id' => $old->team_scope_id,
            'personal_scope_id' => $old->personal_scope_id, 'source_currency' => $teamCurrency,
            'source_remaining' => $newTeamTotal, 'team_currency' => $teamCurrency, 'team_remaining' => $newTeamTotal,
            'personal_currency' => $side === 'personal' ? $options['to'] : $old->personal_currency,
            'personal_remaining' => $personalTotal === null ? null : (string) $personalTotal->toScale(3),
            'migration_run_id' => $runId, 'created_by_user_id' => $actor->id,
            'source_evidence' => json_encode($proof, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function storeManualBasis(object $old, array $data): int
    {
        $existing = DB::table('team_settlement_currency_bases')->where('previous_basis_id', $old->id)
            ->where('migration_run_id', $data['migration_run_id'])->lockForUpdate()->get();
        if ($existing->count() > 1) throw new LogicException('Duplicate basis transition.');
        if ($existing->isNotEmpty()) {
            $saved = $existing->first();
            foreach (['settlement_id', 'version', 'previous_basis_id', 'team_scope_id', 'personal_scope_id',
                'source_currency', 'source_remaining', 'team_currency', 'personal_currency', 'migration_run_id', 'created_by_user_id'] as $field) {
                if ((string) $saved->$field !== (string) $data[$field]) throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            foreach (['team_remaining', 'personal_remaining'] as $field) {
                if (($saved->$field === null) !== ($data[$field] === null)
                    || ($data[$field] !== null && ! BigDecimal::of((string) $saved->$field)->isEqualTo((string) $data[$field]))) {
                    throw new ConflictHttpException(__('lang.scope_preview_changed'));
                }
            }
            if ($this->canonical(json_decode((string) $saved->source_evidence, true, flags: JSON_THROW_ON_ERROR))
                !== $this->canonical(json_decode((string) $data['source_evidence'], true, flags: JSON_THROW_ON_ERROR))) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            return (int) $saved->id;
        }
        $latest = DB::table('team_settlement_currency_bases')->where('settlement_id', $old->settlement_id)
            ->orderByDesc('version')->lockForUpdate()->first();
        if ((int) $latest?->id !== (int) $old->id) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        return app(CurrencyStoredBasisVerifier::class)->insert('team_settlement_currency_bases', $data);
    }

    private function createNextTeamOnly(object $hint, int $runId): int
    {
        $team = FinanceScope::query()->lockForUpdate()->findOrFail($hint->team_scope_id);
        $settlement = DB::table('team_member_settlements')->where('id', $hint->settlement_id)->lockForUpdate()->first();
        if (! $settlement || (int) $settlement->finance_scope_id !== (int) $team->id) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        User::query()->whereKey($settlement->member_user_id)->lockForUpdate()->firstOrFail();
        $personal = FinanceScope::withTrashed()->where('type', 'personal')->where('owner_user_id', $settlement->member_user_id)
            ->lockForUpdate()->first(['id']);
        $run = DB::table('migration_runs')->where('id', $runId)->lockForUpdate()->first();
        $old = DB::table('team_settlement_currency_bases')->where('id', $hint->id)->lockForUpdate()->first();
        if ($personal || ! $old || $old->personal_scope_id !== null || (int) $old->settlement_id !== (int) $settlement->id
            || (int) $old->team_scope_id !== (int) $team->id || ! $run || $run->run_type !== 'currency_change'
            || $run->status !== 'applying' || (int) $run->scope_id !== (int) $team->id || ! $run->started_by_user_id) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $priorRun = DB::table('migration_runs')->where('id', $old->migration_run_id)->lockForUpdate()->first();
        if (! $priorRun || $priorRun->status !== 'published') throw new ConflictHttpException(__('lang.scope_preview_changed'));
        $actor = User::query()->findOrFail($run->started_by_user_id);
        app(ScopeCurrentAccess::class)->assertScopedPreviewAccess($team, $actor);
        app(TimezoneChangePreview::class)->assertAuthorized($team, $actor);
        $options = json_decode((string) $run->options, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($options) || ($options['from'] ?? null) !== $old->team_currency
            || $team->currency_code !== $old->team_currency || ! is_string($options['to'] ?? null)
            || ! is_string($options['rate'] ?? null) || $options['to'] === $options['from']) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $inspection = app(TeamObligationCurrencyInspector::class)->inspect($team, $old->team_currency, current: true);
        $payments = collect($inspection['evidence']['payments'])->where('settlement_id', $settlement->id);
        if (collect($inspection['issues'])->contains(fn (array $issue): bool =>
                (int) ($issue['settlement_id'] ?? 0) === (int) $settlement->id)
            || $payments->isNotEmpty() || ! BigDecimal::of((string) $settlement->amount_paid)->isZero()) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $effective = BigDecimal::of((string) $settlement->amount_due);
        foreach (collect($inspection['evidence']['adjustments'])->where('team_member_settlement_id', $settlement->id) as $adjustment) {
            $effective = $effective->plus((string) $adjustment['amount']);
        }
        if (! $effective->isEqualTo((string) $old->team_remaining)) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        $source = app(\App\Services\Finance\ExactObligationAmount::class)->format(
            app(\App\Services\Finance\ExactObligationAmount::class)->parse($old->source_remaining));
        $converted = app(\App\Services\Finance\CurrencyConversionMath::class)
            ->convert((string) $old->team_remaining, $options['rate'], $options['to']);
        $evidence = ['previous_basis_id' => (int) $old->id, 'payments' => [], 'known_payments' => [],
            'pending_allocations' => [], 'from' => $options['from'], 'to' => $options['to'], 'rate' => $options['rate']];
        $previous = DB::table('team_settlement_currency_bases')->where('previous_basis_id', $old->id)
            ->where('migration_run_id', $runId)->lockForUpdate()->first();
        if ($previous) {
            if ((int) $previous->created_by_user_id !== (int) $actor->id || $previous->source_remaining !== $source
                || $previous->team_currency !== $options['to'] || $previous->personal_scope_id !== null
                || $previous->personal_currency !== null || $previous->personal_remaining !== null
                || ! BigDecimal::of((string) $previous->team_remaining)->isEqualTo($converted)
                || $this->canonical(json_decode((string) $previous->source_evidence, true, flags: JSON_THROW_ON_ERROR)) !== $this->canonical($evidence)) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $this->assertLegacyReservations((int) $previous->id, []);

            return (int) $previous->id;
        }
        $latest = DB::table('team_settlement_currency_bases')->where('settlement_id', $settlement->id)
            ->orderByDesc('version')->lockForUpdate()->first();
        if ((int) $latest?->id !== (int) $old->id) throw new ConflictHttpException(__('lang.scope_preview_changed'));

        return (int) app(CurrencyStoredBasisVerifier::class)->insert('team_settlement_currency_bases', [
            'settlement_id' => $settlement->id, 'version' => (int) $old->version + 1, 'previous_basis_id' => $old->id,
            'team_scope_id' => $team->id, 'personal_scope_id' => null, 'source_currency' => $old->source_currency,
            'source_remaining' => $source, 'team_currency' => $options['to'], 'team_remaining' => $converted,
            'personal_currency' => null, 'personal_remaining' => null, 'migration_run_id' => $runId,
            'created_by_user_id' => $actor->id, 'source_evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function transitionReservations(array $basis, array $records, string $side): array
    {
        $exact = app(\App\Services\Finance\ExactObligationAmount::class);
        $position = BigRational::zero();
        $teamTotal = BigDecimal::zero();
        $personalTotal = BigDecimal::zero();
        $rows = [];
        foreach ($records as $record) {
            if ($record['status'] !== 'pending_confirmation') continue;
            $amount = $exact->parse($record['source_paid_after'])->minus($exact->parse($record['source_paid_before']));
            $before = $exact->format($position);
            $after = $exact->format($position->plus($amount));
            $changedAmount = app(\App\Services\Finance\CumulativeSettlementAllocation::class)->allocate(
                $basis['source_remaining'], $basis[$side.'_remaining'], $before, $exact->format($amount), $basis[$side.'_currency']
            )['payment'];
            $teamAmount = $side === 'team' ? $changedAmount : $record['team_amount'];
            $personalAmount = $side === 'personal' ? $changedAmount : $record['personal_amount'];
            $teamTotal = $teamTotal->plus($teamAmount);
            $personalTotal = $personalTotal->plus($personalAmount);
            $rows[] = ['payment_id' => $record['id'], 'source_paid_before' => $before, 'source_paid_after' => $after,
                'team_amount' => (string) BigDecimal::of($teamAmount)->toScale(3),
                'personal_amount' => (string) BigDecimal::of($personalAmount)->toScale(3)];
            $position = $position->plus($amount);
        }
        if ($teamTotal->isGreaterThan($basis['team_remaining']) || $personalTotal->isGreaterThan($basis['personal_remaining'])) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }

        return $rows;
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) return $value;
        if (! array_is_list($value)) ksort($value);
        foreach ($value as $key => $child) $value[$key] = $this->canonical($child);

        return $value;
    }
}
