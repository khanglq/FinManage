<?php

namespace App\Http\Controllers\Teams;

use App\Enums\FinanceOperationStatus;
use App\Enums\TeamContributionEntryMode;
use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Models\FinanceScope;
use App\Models\TeamContribution;
use App\Models\Transaction;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\TransactionCurrencyReader;
use App\Services\Teams\TeamDebtReport;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class TeamReportController extends Controller
{
    public function index(Request $request, FinanceScope $team): Response
    {
        $transactionQuery = Transaction::query()
            ->where('finance_scope_id', $team->id)
            ->where('status', 'settled')
            ->with(['subCategory.category', 'account'])
            ->orderBy('transaction_date')
            ->orderBy('id');
        $categoryScope = app(CategoryScopeService::class);
        $context = FinanceContext::team($team);
        $categoryScope->includingArchived()->applyToTransactions($transactionQuery, $request->user(), $context);
        $transactions = $transactionQuery->get();
        $knownTransactions = $transactions->filter(fn (Transaction $transaction): bool => $this->currency($transaction) !== 'UNKNOWN');
        $unknownCurrencyCount = $transactions->count() - $knownTransactions->count();
        $groups = $knownTransactions->groupBy(fn (Transaction $transaction): string => $this->currency($transaction));
        if ($transactions->isEmpty()) {
            $groups->put((string) config('finmanage.currency', 'VND'), collect());
        }
        $summaries = $groups->sortKeys()->map(fn (Collection $items): array => $this->transactionTotals($items))->all();
        $contributions = TeamContribution::query()
            ->where('finance_scope_id', $team->id)
            ->whereHas('operation.teamInflowLink.transaction', fn ($query) => $categoryScope->includingArchived()
                ->applyToTransactions($query, $request->user(), $context))
            ->with(['operation:id,status', 'operation.teamInflowLink.transaction.account'])
            ->get();
        $knownContributions = $contributions->filter(fn (TeamContribution $item): bool => $this->contributionCurrency($item) !== 'UNKNOWN');
        $unknownContributionCount = $contributions->count() - $knownContributions->count();
        $contributionGroups = $knownContributions->groupBy(fn (TeamContribution $item): string => $this->contributionCurrency($item));
        if ($contributions->isEmpty()) {
            $contributionGroups->put((string) config('finmanage.currency', 'VND'), collect());
        }
        $contributionSummaries = $contributionGroups->sortKeys()->map(fn (Collection $items): array => $this->contributionSummary($items))->all();

        $categoryRows = $knownTransactions
            ->groupBy(fn (Transaction $transaction): string => ($transaction->sub_category_id ?? 'none').'|'.$this->currency($transaction))
            ->map(function ($items): array {
                $first = $items->first();

                return [
                    'sub_category_id' => $first?->sub_category_id,
                    'currency' => $this->currency($first),
                    'category' => $first?->subCategory?->category?->name,
                    'sub_category' => $first?->subCategory?->name,
                    ...$this->transactionTotals($items),
                ];
            })
            ->values();

        $debtReport = app(TeamDebtReport::class)->forUser($team, $request->user());

        return Inertia::render('Teams/Reports', [
            'team' => ['id' => $team->id, 'name' => $team->name, 'code' => $team->code],
            'summary' => $unknownCurrencyCount === 0 && count($summaries) === 1 ? reset($summaries) : null,
            'summary_by_currency' => $summaries,
            'unknown_currency_count' => $unknownCurrencyCount,
            'debt_summary' => $debtReport['summary'],
            'debt_summary_unavailable' => $debtReport['unavailable'],
            'contribution_summary' => $unknownContributionCount === 0 && count($contributionSummaries) === 1 ? reset($contributionSummaries) : null,
            'contribution_summary_by_currency' => $contributionSummaries,
            'unknown_contribution_currency_count' => $unknownContributionCount,
            'category_rows' => $categoryRows,
            'recent_transactions' => $transactions
                ->sortByDesc(fn (Transaction $transaction): string => $transaction->transaction_date?->format('Y-m-d').'-'.str_pad((string) $transaction->id, 12, '0', STR_PAD_LEFT))
                ->take(20)
                ->values()
                ->map(fn (Transaction $transaction): array => [
                    'id' => $transaction->id,
                    'name' => $transaction->name,
                    'type' => $transaction->type,
                    'status' => $transaction->status,
                    'amount' => $transaction->amount,
                    'currency' => $this->currency($transaction),
                    'transaction_date' => $transaction->transaction_date?->toDateString(),
                ]),
        ]);
    }

    private function transactionTotals(Collection $transactions): array
    {
        $income = BigDecimal::zero();
        $expense = BigDecimal::zero();
        foreach ($transactions as $transaction) {
            if ($transaction->type === 'income') {
                $income = $income->plus($transaction->amount);
            } elseif ($transaction->type === 'expense') {
                $expense = $expense->plus($transaction->amount);
            }
        }

        return [
            'income_total' => (string) $income->toScale(3),
            'expense_total' => (string) $expense->toScale(3),
            'net_total' => (string) $income->minus($expense)->toScale(3),
            'transaction_count' => $transactions->count(),
        ];
    }

    private function currency(Transaction $transaction): string
    {
        return app(TransactionCurrencyReader::class)->historical($transaction);
    }

    private function contributionSummary(Collection $contributions): array
    {
        return [
            'total_amount' => $this->formatContributionAmount($contributions),
            'pending_amount' => $this->formatContributionAmount($contributions->filter(fn (TeamContribution $item): bool => $item->operation?->status === FinanceOperationStatus::PendingConfirmation)),
            'confirmed_amount' => $this->formatContributionAmount($contributions->filter(fn (TeamContribution $item): bool => $item->operation?->status === FinanceOperationStatus::Confirmed)),
            'rejected_amount' => $this->formatContributionAmount($contributions->filter(fn (TeamContribution $item): bool => $item->operation?->status === FinanceOperationStatus::Rejected)),
            'member_personal_amount' => $this->formatContributionAmount($contributions->where('entry_mode', TeamContributionEntryMode::MemberPersonal)),
            'team_recorded_amount' => $this->formatContributionAmount($contributions->where('entry_mode', TeamContributionEntryMode::TeamRecorded)),
            'total_count' => $contributions->count(),
        ];
    }

    private function contributionCurrency(TeamContribution $contribution): string
    {
        $transaction = $contribution->operation?->teamInflowLink?->transaction;

        return $transaction ? $this->currency($transaction) : 'UNKNOWN';
    }

    private function formatContributionAmount(Collection $contributions): string
    {
        return (string) $contributions->reduce(
            fn (BigDecimal $sum, TeamContribution $item): BigDecimal => $sum->plus($item->amount),
            BigDecimal::zero(),
        )->toScale(3);
    }
}
