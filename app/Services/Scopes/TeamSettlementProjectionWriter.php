<?php

namespace App\Services\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\User;
use App\Services\Finance\TeamSplitCurrencyProjection;
use App\Services\Finance\CurrencyCatalog;
use App\Services\Finance\ExactObligationAmount;
use App\Services\Finance\SettlementCurrencyAllocation;
use App\Services\Finance\CumulativeSettlementAllocation;
use App\Services\Finance\CurrencyConversionMath;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Stages an unpaid Team obligation basis from the converted split and adjustment projection. */
final class TeamSettlementProjectionWriter
{
    public function stage(int $basisId, int $runId): int
    {
        if (DB::transactionLevel() < 1) throw new LogicException('A fenced transaction is required.');
        $hint = DB::table('team_settlement_currency_bases')->where('id', $basisId)->first();
        if (! $hint) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        $ids = [(int) $hint->team_scope_id];
        if ($hint->personal_scope_id) $ids[] = (int) $hint->personal_scope_id;
        sort($ids, SORT_NUMERIC);
        foreach ($ids as $id) {
            if (! DB::table('finance_scopes')->where('id', $id)->lockForUpdate()->first(['id'])) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
        }
        $run = DB::table('migration_runs')->where('id', $runId)->lockForUpdate()->first();
        $old = DB::table('team_settlement_currency_bases')->where('id', $basisId)->lockForUpdate()->first();
        if (! $run || ! $old || (int) $old->team_scope_id !== (int) $hint->team_scope_id
            || (int) ($old->personal_scope_id ?? 0) !== (int) ($hint->personal_scope_id ?? 0)
            || $run->run_type !== 'currency_change' || $run->status !== 'applying'
            || (int) $run->scope_id !== (int) $old->team_scope_id || ! $run->started_by_user_id) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $priorRun = DB::table('migration_runs')->where('id', $old->migration_run_id)->lockForUpdate()->first();
        if (! ($priorRun && ($priorRun->status === 'published'
            || ((int) $priorRun->id === $runId && $priorRun->status === 'applying')))
            && ! app(TeamSplitSettlementBasis::class)->validOrigin($old)) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $team = FinanceScope::query()->lockForUpdate()->findOrFail($old->team_scope_id);
        $settlement = DB::table('team_member_settlements')->where('id', $old->settlement_id)->lockForUpdate()->first();
        if (! $settlement || $team->type !== FinanceScopeType::Team
            || (int) $settlement->finance_scope_id !== (int) $team->id || $team->currency_code !== $old->team_currency
            || ! isset(CurrencyCatalog::SCALES[$old->source_currency])
            || ($old->personal_scope_id === null && ($old->personal_currency !== null || $old->personal_remaining !== null))
            || ($old->personal_scope_id !== null && ($old->personal_currency === null
                || ($old->personal_remaining === null && $old->personal_currency === $old->team_currency)))) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        app(ExactObligationAmount::class)->parse((string) $old->source_remaining);
        $member = User::query()->whereKey($settlement->member_user_id)->lockForUpdate()->firstOrFail();
        $personal = FinanceScope::withTrashed()->where('type', 'personal')->where('owner_user_id', $member->id)
            ->orderBy('id')->lockForUpdate()->limit(2)->get();
        if ($old->personal_scope_id === null) {
            if ($personal->isNotEmpty()) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        } elseif ($personal->count() !== 1 || (int) $personal[0]->id !== (int) $old->personal_scope_id
            || $personal[0]->trashed() || $personal[0]->status !== 'active' || $personal[0]->currency_code !== $old->personal_currency) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $actor = User::query()->findOrFail($run->started_by_user_id);
        app(ScopeCurrentAccess::class)->assertScopedPreviewAccess($team, $actor);
        app(TimezoneChangePreview::class)->assertAuthorized($team, $actor);
        $options = json_decode((string) $run->options, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($options) || ($options['from'] ?? null) !== $old->team_currency
            || ! is_string($options['to'] ?? null) || $options['to'] === $old->team_currency
            || ! is_string($options['rate'] ?? null)) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $splits = app(CurrencyChangeRows::class)->query($team, 'team_transaction_splits')->orderBy('id')->lockForUpdate()->get()
            ->map(fn ($row): array => ['id' => (int) $row->id, 'transaction_id' => (int) $row->transaction_id,
                'settlement_id' => $row->team_member_settlement_id === null ? null : (int) $row->team_member_settlement_id,
                'amount' => (string) $row->amount, 'status' => $row->status])->all();
        $adjustments = app(CurrencyChangeRows::class)->query($team, 'settlement_adjustments')->orderBy('id')->lockForUpdate()->get()
            ->map(fn ($row): array => ['id' => (int) $row->id, 'settlement_id' => (int) $row->team_member_settlement_id,
                'amount' => (string) $row->amount])->all();
        $effective = BigDecimal::of((string) $settlement->amount_due);
        foreach ($adjustments as $adjustment) {
            if ($adjustment['settlement_id'] === (int) $settlement->id) $effective = $effective->plus($adjustment['amount']);
        }
        $paid = BigDecimal::of((string) $settlement->amount_paid);
        if (! $effective->minus($paid)->isEqualTo((string) $old->team_remaining)) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $inspection = app(TeamObligationCurrencyInspector::class)->inspect($team, $old->team_currency, current: true);
        if (collect($inspection['issues'])->contains(fn (array $issue): bool =>
            (int) ($issue['settlement_id'] ?? 0) === (int) $settlement->id)) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $payments = DB::table('team_settlement_payments')->where('settlement_id', $settlement->id)
            ->orderBy('id')->lockForUpdate()->get();
        if ($old->personal_scope_id !== null && $old->personal_remaining === null && $payments->isNotEmpty()) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $paymentRows = $payments->map(fn ($payment): array => ['id' => (int) $payment->id,
            'status' => $payment->status, 'amount' => (string) $payment->amount])->all();
        $projection = app(TeamSplitCurrencyProjection::class)->project(
            $splits, $options['rate'], $options['to'], $adjustments, $inspection['closed_history']
        );
        $newDue = $projection['settlement_effective_due'][(int) $settlement->id] ?? null;
        if ($newDue === null || BigDecimal::of($newDue)->isNegative()) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        $allocation = app(SettlementCurrencyAllocation::class)->allocate((string) $effective, $newDue, $paymentRows, $options['to']);
        $amount = $allocation['remaining'];
        $personalRemaining = $old->personal_remaining;
        $components = null;
        if ($old->personal_scope_id !== null && $personalRemaining === null) {
            $components = app(TeamSplitSettlementBasis::class)->unpricedComponents($old);
            $personalTotal = BigDecimal::zero();
            foreach ($components as $id => &$component) {
                $component['team_amount'] = $projection['split_amounts'][$id] ?? throw new ConflictHttpException(__('lang.scope_preview_changed'));
                if ($component['personal_amount'] === null && $options['to'] === $old->personal_currency) {
                    $component['personal_amount'] = $component['team_amount'];
                }
                if ($component['personal_amount'] === null) $personalTotal = null;
                elseif ($personalTotal !== null) $personalTotal = $personalTotal->plus((string) $component['personal_amount']);
            }
            unset($component);
            $personalRemaining = $personalTotal === null ? null : (string) $personalTotal->toScale(3);
        }
        $reservations = [];
        $paymentProjections = [];
        $knownPayments = [];
        foreach ($payments as $payment) {
            $knownPayments[] = ['id' => (int) $payment->id, 'status' => $payment->status];
            if ($payment->status === 'confirmed') {
                $newAmount = $allocation['payments'][(int) $payment->id];
            } elseif ($payment->status === 'rejected') {
                $newAmount = app(CurrencyConversionMath::class)->convert((string) $payment->amount, $options['rate'], $options['to']);
            } else {
                $pending = DB::table('team_settlement_currency_allocations')->where('basis_id', $old->id)
                    ->where('payment_id', $payment->id)->lockForUpdate()->first();
                if (! $pending || $old->personal_scope_id === null) throw new ConflictHttpException(__('lang.scope_preview_changed'));
                $exact = app(ExactObligationAmount::class);
                $before = $exact->parse($pending->source_paid_before);
                $after = $exact->parse($pending->source_paid_after);
                if ($after->isLessThanOrEqualTo($before)) throw new ConflictHttpException(__('lang.scope_preview_changed'));
                $newAmount = app(CumulativeSettlementAllocation::class)->allocate(
                    $old->source_remaining, $amount, $exact->format($before), $exact->format($after->minus($before)), $options['to']
                )['payment'];
                $reservations[] = ['payment_id' => (int) $payment->id, 'source_paid_before' => $exact->format($before),
                    'source_paid_after' => $exact->format($after), 'team_amount' => $newAmount,
                    'personal_amount' => (string) BigDecimal::of((string) $pending->personal_amount)->toScale(3)];
            }
            $paymentProjections[] = ['id' => (int) $payment->id, 'status' => $payment->status,
                'team_transaction_id' => (int) $payment->team_payment_transaction_id, 'team_amount' => $newAmount];
        }
        $evidence = ['previous_basis_id' => (int) $old->id, 'from' => $options['from'], 'to' => $options['to'],
            'rate' => $options['rate'], 'effective_due' => $newDue, 'team_paid' => $allocation['paid'],
            'payment_projections' => $paymentProjections, 'known_payments' => $knownPayments, 'pending_allocations' => $reservations];
        if ($components !== null) $evidence['components'] = array_values($components);
        $existing = DB::table('team_settlement_currency_bases')->where('previous_basis_id', $old->id)->lockForUpdate()->first();
        if ($existing) {
            if ((int) $existing->migration_run_id !== $runId || (int) $existing->created_by_user_id !== (int) $actor->id
                || (int) $existing->version !== (int) $old->version + 1
                || (int) $existing->team_scope_id !== (int) $team->id
                || (int) ($existing->personal_scope_id ?? 0) !== (int) ($old->personal_scope_id ?? 0)
                || $existing->team_currency !== $options['to'] || $existing->source_currency !== $old->source_currency
                || $existing->source_remaining !== $old->source_remaining || $existing->personal_currency !== $old->personal_currency
                || ($personalRemaining === null ? $existing->personal_remaining !== null
                    : ($existing->personal_remaining === null
                        || ! BigDecimal::of((string) $existing->personal_remaining)->isEqualTo((string) $personalRemaining)))
                || ! BigDecimal::of((string) $existing->team_remaining)->isEqualTo($amount)
                || app(CurrencyAuditFingerprint::class)->for(json_decode((string) $existing->source_evidence, true, flags: JSON_THROW_ON_ERROR))
                    !== app(CurrencyAuditFingerprint::class)->for($evidence)) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            return (int) $existing->id;
        }
        $latest = DB::table('team_settlement_currency_bases')->where('settlement_id', $settlement->id)
            ->orderByDesc('version')->lockForUpdate()->first();
        if ((int) $latest?->id !== (int) $old->id) throw new ConflictHttpException(__('lang.scope_preview_changed'));

        $newId = (int) app(CurrencyStoredBasisVerifier::class)->insert('team_settlement_currency_bases', [
            'settlement_id' => $settlement->id, 'version' => (int) $old->version + 1, 'previous_basis_id' => $old->id,
            'team_scope_id' => $team->id, 'personal_scope_id' => $old->personal_scope_id, 'source_currency' => $old->source_currency,
            'source_remaining' => $old->source_remaining, 'team_currency' => $options['to'], 'team_remaining' => $amount,
            'personal_currency' => $old->personal_currency, 'personal_remaining' => $personalRemaining,
            'migration_run_id' => $runId, 'created_by_user_id' => $actor->id,
            'source_evidence' => json_encode($evidence, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($reservations as $reservation) {
            app(CurrencyStoredBasisVerifier::class)->insert('team_settlement_currency_allocations', [
                ...$reservation, 'basis_id' => $newId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $newId;
    }
}
