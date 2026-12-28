<?php

namespace App\Services\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Internal Personal conversion, including reconciled settlement payment legs. */
final class PersonalObligationCurrencyChangeEngine implements CurrencyChangeEngine
{
    public function ready(): bool
    {
        return true;
    }

    public function supportsOpenObligations(FinanceScope $scope, string $destination): bool
    {
        $member = (int) $scope->owner_user_id;
        $splits = DB::table('team_transaction_splits')->where('member_user_id', $member)
            ->whereIn('status', ['pending', 'included'])->whereNull('team_member_settlement_id')
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($splits as $split) {
            if ($split->status !== 'pending') return false;
            $team = FinanceScope::query()->lockForUpdate()->find($split->finance_scope_id);
            $basis = app(TeamSplitBasisWriter::class)->current($split);
            if (! $team) return false;
            if (! $basis && $team->currency_code !== $scope->currency_code && $destination !== $team->currency_code) return false;
            if ($basis) {
                $run = DB::table('migration_runs')->where('id', $basis->migration_run_id)->lockForUpdate()->first();
                if (! $run || $run->status !== 'published' || (int) $basis->personal_scope_id !== (int) $scope->id
                    || (int) $basis->team_scope_id !== (int) $team->id || $basis->team_currency !== $team->currency_code
                    || $basis->personal_currency !== $scope->currency_code
                    || ! \Brick\Math\BigDecimal::of((string) $basis->team_amount)->isEqualTo((string) $split->amount)) return false;
            }
        }

        return $this->hasSupportedPaymentLinks($scope);
    }

    public function hasSupportedPaymentLinks(FinanceScope $scope): bool
    {
        $payments = DB::table('team_settlement_payments')->where('member_user_id', $scope->owner_user_id)
            ->orderBy('id')->lockForUpdate()->get(['personal_transaction_id']);
        $links = DB::table('finance_operation_transactions as link')
            ->join('transactions as transaction', 'transaction.id', '=', 'link.transaction_id')
            ->where('transaction.finance_scope_id', $scope->id)->orderBy('link.id')->lockForUpdate()
            ->get(['link.transaction_id', 'link.role']);
        if ($payments->contains(fn ($payment): bool => $payment->personal_transaction_id === null)) return false;
        $contributions = app(ContributionCurrencyInspector::class)->transactionIds($scope);
        if ($contributions === null) return false;
        $expected = $payments->pluck('personal_transaction_id')->map(fn ($id): int => (int) $id)
            ->merge($contributions)->sort()->values()->all();
        $actual = $links->pluck('transaction_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();

        return $expected === $actual && ! $links->contains(fn ($link): bool => $link->role !== 'personal_outflow');
    }

    public function apply(FinanceScope $scope, array $preview, int $runId): void
    {
        if (DB::transactionLevel() < 1 || $scope->type !== FinanceScopeType::Personal
            || ($preview['exceptions'] ?? []) !== [] || ! $this->supportsOpenObligations($scope, $preview['to'])) {
            throw new LogicException('A supported fenced Personal conversion is required.');
        }
        foreach ($preview['counts'] as $table => $count) {
            if (! in_array($table, ['accounts', 'transactions', 'budgets', 'goals', 'goal_progress_history'], true) && $count !== 0) {
                throw new LogicException('Unsupported Personal monetary data.');
            }
        }
        $splits = DB::table('team_transaction_splits')->where('member_user_id', $scope->owner_user_id)
            ->where('status', 'pending')->whereNull('team_member_settlement_id')->orderBy('id')->lockForUpdate()->get();
        foreach ($splits as $split) app(TeamSplitBasisWriter::class)->stagePersonal($scope, $split, $preview, $runId);
        $settlements = DB::table('team_member_settlements')->where('member_user_id', $scope->owner_user_id)
            ->where(fn ($query) => $query->whereIn('status', ['open', 'pending_confirmation', 'partial', 'overdue'])
                ->orWhereIn('id', DB::table('team_settlement_payments')->where('member_user_id', $scope->owner_user_id)->select('settlement_id')))
            ->orderBy('finance_scope_id')->orderBy('id')->lockForUpdate()->get();
        $overrides = [];
        $closedHistory = [];
        foreach ($settlements as $settlement) {
            $team = FinanceScope::query()->lockForUpdate()->findOrFail($settlement->finance_scope_id);
            if ($settlement->status === 'paid') {
                $closedHistory[$team->id] ??= app(TeamObligationCurrencyInspector::class)
                    ->inspect($team, $team->currency_code, current: true)['closed_history'];
                // The Personal transaction is still converted by applyLedger. Do not invent a remaining debt.
                if (isset($closedHistory[$team->id][$settlement->id])) continue;
            }
            $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $settlement->id)
                ->orderByDesc('version')->lockForUpdate()->first();
            $basisId = $basis ? (int) $basis->id
                : app(TeamSettlementBasisWriter::class)->createLegacy((int) $settlement->id, $team, $scope, $runId);
            if ($basis && (int) $basis->personal_scope_id !== (int) $scope->id) {
                throw new ConflictHttpException(__('lang.scope_preview_changed'));
            }
            $nextId = app(TeamSettlementBasisWriter::class)->createNext($basisId, $runId);
            $next = DB::table('team_settlement_currency_bases')->where('id', $nextId)->lockForUpdate()->first();
            $evidence = $next ? json_decode((string) $next->source_evidence, true) : null;
            $payments = DB::table('team_settlement_payments')->where('settlement_id', $settlement->id)
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($payments as $payment) {
                if ($payment->status !== 'pending_confirmation') continue;
                $componentReservation = collect($evidence['component_payment_projections'] ?? [])
                    ->firstWhere('payment_id', (int) $payment->id);
                if ($componentReservation) {
                    $overrides[(int) $payment->personal_transaction_id] = (string) $componentReservation['personal_amount'];
                    continue;
                }
                $allocation = DB::table('team_settlement_currency_allocations')->where('basis_id', $nextId)
                    ->where('payment_id', $payment->id)->lockForUpdate()->first();
                if (! $allocation) throw new ConflictHttpException(__('lang.scope_preview_changed'));
                $overrides[(int) $payment->personal_transaction_id] = (string) $allocation->personal_amount;
            }
        }
        app(StandaloneCurrencyChangeEngine::class)->applyLedger($scope, $preview, $runId, $overrides);
    }
}
