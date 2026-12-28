<?php

namespace App\Services\Projects;

use App\Enums\TransactionType;
use App\Finance\FinanceContext;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Goal;
use App\Models\Project;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\TransactionCurrencyReader;
use App\Services\Finance\BudgetProgress;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ProjectDashboardSummaryQuery
{
    public function __construct(private readonly CategoryScopeService $categoryScopeService) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(User $user, Project $project): array
    {
        $allowedSubCategoryIds = $this->categoryScopeService
            ->includingArchived()->forUser($user, FinanceContext::project($project))
            ->allowedSubCategoryIds();
        $transactions = Transaction::query()
            ->forProject($project)
            ->with(['account', 'subCategory.category'])
            ->tap(fn (Builder $query): Builder => $this->applyStrictTransactionScope($query, $allowedSubCategoryIds))
            ->orderByEffectiveDate('desc')
            ->orderBy('id')
            ->get();
        $settled = $transactions->where('status', 'settled')->whereIn('type', [TransactionType::Income->value, TransactionType::Expense->value]);
        $knownTransactions = $settled->filter(fn (Transaction $transaction): bool => $this->currency($transaction) !== 'UNKNOWN');
        $accounts = $user->can('accounts.view')
            ? Account::query()
                ->forProject($project)
                ->where('finance_scope_id', $project->finance_scope_id)
                ->where('is_active', true)
                ->get()
            : collect();
        $budgets = $user->can('budgets.view')
            ? Budget::query()
                ->forProject($project)
                ->with(['subCategory.category'])
                ->tap(fn (Builder $query): Builder => $this->applyStrictTransactionScope($query, $allowedSubCategoryIds))
                ->latest('period_start')
                ->get()
            : collect();
        $goals = $user->can('goals.view')
            ? Goal::query()->forProject($project)->with('account')->latest()->get()
            : collect();

        $knownAccounts = $accounts->filter(fn (Account $account): bool => trim((string) $account->currency) !== '');
        $unknownCount = $settled->count() - $knownTransactions->count() + $accounts->count() - $knownAccounts->count();
        $transactionGroups = $knownTransactions->groupBy(fn (Transaction $transaction): string => $this->currency($transaction));
        $accountGroups = $knownAccounts->groupBy(fn (Account $account): string => strtoupper(trim((string) $account->currency)));
        $currencies = $transactionGroups->keys()->merge($accountGroups->keys())->unique()->sort()->values();
        if ($currencies->isEmpty() && $unknownCount === 0) {
            $currencies->push((string) config('finmanage.currency', 'VND'));
        }
        $summaries = $currencies->mapWithKeys(function (string $currency) use ($transactionGroups, $accountGroups, $project, $user): array {
            $items = $transactionGroups->get($currency, collect());
            $income = $this->sum($items->where('type', TransactionType::Income->value));
            $expense = $this->sum($items->where('type', TransactionType::Expense->value));
            $accountRows = $accountGroups->get($currency, collect())->map(fn (Account $account): array => [
                'currency' => $account->currency,
                ...$account->projectReportAmountsFor($user, $project),
            ]);
            $balance = app(\App\Services\Finance\AccountBalanceSummary::class)->total($accountRows);

            return [$currency => [
                'income_total' => (string) $income->toScale(3),
                'expense_total' => (string) $expense->toScale(3),
                'balance' => (string) $income->minus($expense)->toScale(3),
                'account_balance_total' => $balance['amount'] ?? null,
                'transaction_count' => $items->count(),
            ]];
        })->all();
        $single = $unknownCount === 0 && count($summaries) === 1 ? reset($summaries) : null;
        return [
            'summary' => [
                'income_total' => $single['income_total'] ?? null,
                'expense_total' => $single['expense_total'] ?? null,
                'balance' => $single['balance'] ?? null,
                'account_balance_total' => $single['account_balance_total'] ?? null,
                'transaction_count' => $settled->count(),
                'budget_count' => $budgets->count(),
                'goal_count' => $goals->count(),
            ],
            'summary_by_currency' => $summaries,
            'unknown_currency_count' => $unknownCount,
            'project_category_breakdown' => $this->breakdown($knownTransactions),
            'recent_transactions' => ($user->can('transactions.view') ? $transactions : collect())
                ->take(8)
                ->map(fn (Transaction $transaction): array => [
                    'id' => $transaction->id,
                    'name' => $transaction->name,
                    'type' => $transaction->type,
                    'status' => $transaction->status,
                    'amount' => $transaction->amount,
                    'currency' => $this->currency($transaction),
                    'transaction_date' => $transaction->transaction_date?->toDateString(),
                    'display_date' => $transaction->effectiveDate()?->toDateString(),
                    'account' => $transaction->account?->name,
                    'project_category' => $this->categoryLabel($transaction),
                ])
                ->values(),
            'budgets' => $budgets
                ->take(5)
                ->map(fn (Budget $budget): array => $this->serializeBudget($project, $budget, $allowedSubCategoryIds))
                ->values(),
            'goals' => $goals->take(5)->values(),
        ];
    }

    /**
     * @param  list<int>  $allowedSubCategoryIds
     * @return array<string, mixed>
     */
    private function serializeBudget(Project $project, Budget $budget, array $allowedSubCategoryIds): array
    {
        $start = $budget->period_start->copy()->startOfMonth()->toDateString();
        $end = $budget->period_start->copy()->endOfMonth()->toDateString();
        $usedTransactions = Transaction::query()
            ->forProject($project)
            ->where('type', TransactionType::Expense->value)
            ->where('status', 'settled')
            ->whereDate('transaction_date', '>=', $start)
            ->whereDate('transaction_date', '<=', $end)
            ->tap(fn (Builder $query): Builder => $this->applyStrictTransactionScope($query, $allowedSubCategoryIds))
            ->where('sub_category_id', $budget->sub_category_id)
            ->with('account')->get();
        $progress = app(BudgetProgress::class)->calculate($budget, $usedTransactions);

        return [
            'id' => $budget->id,
            'sub_category_id' => $budget->sub_category_id,
            'project_sub_category' => $budget->subCategory ? [
                'id' => $budget->subCategory->id,
                'name' => $budget->subCategory->name,
                'category' => $budget->subCategory->category?->name,
            ] : null,
            'period_start' => $budget->period_start->toDateString(),
            'amount' => $budget->amount,
            'is_active' => $budget->is_active,
            ...$progress,
        ];
    }

    /**
     * @param  Collection<int, Transaction>  $transactions
     * @return Collection<int, array<string, string>>
     */
    private function breakdown(Collection $transactions): Collection
    {
        return $transactions
            ->filter(fn (Transaction $transaction): bool => $this->categoryLabel($transaction) !== null)
            ->groupBy(fn (Transaction $transaction): string => $this->categoryLabel($transaction).'|'.$this->currency($transaction))
            ->map(fn (Collection $items): array => [
                'label' => $this->categoryLabel($items->first()),
                'currency' => $this->currency($items->first()),
                'amount' => (string) $this->sum($items)->toScale(3),
            ])
            ->sortBy('label')
            ->values();
    }

    private function currency(Transaction $transaction): string
    {
        return app(TransactionCurrencyReader::class)->historical($transaction);
    }

    private function sum(Collection $transactions): BigDecimal
    {
        return $transactions->reduce(fn (BigDecimal $total, Transaction $transaction): BigDecimal => $total->plus($transaction->amount), BigDecimal::zero());
    }

    private function categoryLabel(Transaction $transaction): ?string
    {
        $subCategory = $transaction->subCategory;

        if (! $subCategory) {
            return null;
        }

        return collect([$subCategory->category?->name, $subCategory->name])
            ->filter()
            ->implode(' / ');
    }

    /**
     * @param  list<int>  $allowedSubCategoryIds
     */
    private function applyStrictTransactionScope(Builder $query, array $allowedSubCategoryIds): Builder
    {
        if ($allowedSubCategoryIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('sub_category_id', $allowedSubCategoryIds);
    }
}
