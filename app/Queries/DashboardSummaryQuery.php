<?php

namespace App\Queries;

use App\Enums\TransactionType;
use App\Finance\FinanceContext;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Goal;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Auth\PermissionTeamContext;
use App\Services\Projects\ProjectAccessService;
use App\Services\Finance\TransactionCurrencyReader;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class DashboardSummaryQuery
{
    /**
     * @return array<string, mixed>
     */
    public function handle(User $user, ?CarbonImmutable $date = null, ?FinanceContext $context = null): array
    {
        if ($context === null || ! $context->isGlobal()) {
            throw new \InvalidArgumentException('Dashboard summary requires an explicit organization context.');
        }
        if ($date === null) {
            $scope = \App\Models\FinanceScope::query()->findOrFail($context->financeScopeId());
            try {
                $date = app(\App\Services\Scopes\BusinessClock::class)->localInstant($scope->business_timezone);
            } catch (\InvalidArgumentException) {
                abort(409, __('lang.business_timezone_unknown'));
            }
        }
        $start = $date->startOfMonth()->toDateString();
        $end = $date->endOfMonth()->toDateString();
        $canViewTransactions = $user->can('transactions.view');
        $canViewAccounts = $user->can('accounts.view');
        $canViewBudgets = $user->can('budgets.view');
        $canViewGoals = $user->can('goals.view');
        $canViewCalendar = $user->can('calendar.view');

        $monthTransactionItems = $canViewTransactions ? Transaction::query()
            ->withinHistoricalCategoryScope($user, $context)
            ->where('status', 'settled')
            ->whereIn('type', [TransactionType::Income->value, TransactionType::Expense->value])
            ->whereDate('transaction_date', '>=', $start)->whereDate('transaction_date', '<=', $end)
            ->with('subCategory.category')->get() : collect();
        $upcoming = $canViewTransactions ? Transaction::query()
            ->withinHistoricalCategoryScope($user, $context)
            ->whereIn('type', [TransactionType::UpcomingIncome->value, TransactionType::UpcomingExpense->value])
            ->whereIn('status', ['upcoming', 'pending'])->get() : collect();
        [$cashByCurrency, $unknownCurrencyCount] = $this->cashflowByCurrency($monthTransactionItems, $upcoming, $date);
        $singleCash = $unknownCurrencyCount === 0 && count($cashByCurrency) === 1 ? reset($cashByCurrency) : null;

        $accounts = $canViewAccounts
            ? Account::query()
                ->forFinanceScope($context->financeScopeId())
                ->where('is_active', true)
                ->orderBy('name')
                ->get()
                ->map(fn (Account $account): array => [
                    'id' => $account->id,
                    'name' => $account->name,
                    'account_number' => $account->account_number,
                    'currency' => $account->currency,
                    ...$account->reportAmountsFor($user, null, null, $context),
                ])
            : collect();
        $accountBalanceTotal = app(\App\Services\Finance\AccountBalanceSummary::class)->total($accounts);
        [$monthlyTrends, $monthlyUnknown] = $canViewTransactions ? $this->trendsByCurrency($user, $context, $date->startOfMonth()->subMonths(5), 6) : [[], 0];
        [$yearlyTrends, $yearlyUnknown] = $canViewTransactions ? $this->trendsByCurrency($user, $context, $date->startOfYear(), 12) : [[], 0];

        return [
            'period' => ['start' => $start, 'end' => $end],
            'summary' => [
                'income_total' => $singleCash['income_total'] ?? null,
                'expense_total' => $singleCash['expense_total'] ?? null,
                'income_today_total' => $singleCash['income_today_total'] ?? null,
                'expense_today_total' => $singleCash['expense_today_total'] ?? null,
                'balance' => $singleCash['balance'] ?? null,
                'upcoming_income_total' => $singleCash['upcoming_income_total'] ?? null,
                'upcoming_expense_total' => $singleCash['upcoming_expense_total'] ?? null,
                'account_balance_total' => $accountBalanceTotal['amount'] ?? null,
                'account_balance_currency' => $accountBalanceTotal['currency'] ?? null,
            ],
            'summary_by_currency' => $cashByCurrency,
            'unknown_currency_count' => $unknownCurrencyCount,
            'accounts' => $accounts,
            'monthly_trend' => $monthlyUnknown === 0 && count($monthlyTrends) === 1 ? reset($monthlyTrends) : [],
            'income_vs_expense_year' => $yearlyUnknown === 0 && count($yearlyTrends) === 1 ? reset($yearlyTrends) : [],
            'income_vs_expense_year_by_currency' => $yearlyTrends,
            'trend_unknown_currency_count' => $yearlyUnknown,
            'income_by_category' => $this->categoryBreakdown($monthTransactionItems, TransactionType::Income),
            'expense_by_category' => $this->categoryBreakdown($monthTransactionItems, TransactionType::Expense),
            'budgets' => $canViewBudgets ? $this->budgetUsage($user, $context, $start, $end) : collect(),
            'goals' => $canViewGoals ? Goal::query()->forFinanceScope($context->financeScopeId())->latest()->limit(5)->get() : collect(),
            'latest_income' => $canViewTransactions ? $this->latestTransactions($user, $context, TransactionType::Income) : collect(),
            'latest_expense' => $canViewTransactions ? $this->latestTransactions($user, $context, TransactionType::Expense) : collect(),
            'calendar_preview' => $canViewCalendar ? $this->calendarPreview($user, $context, $start, $end) : collect(),
            'project_overview' => $this->projectOverview($user),
            'recent_transactions' => $canViewTransactions
                ? Transaction::query()
                    ->withinCategoryScope($user, $context)
                    ->with(['account:id,name,currency', 'subCategory.category'])
                    ->orderByEffectiveDate('desc')->latest('id')
                    ->limit(8)
                    ->get()
                : collect(),
        ];
    }

    /** @return array{array<string, array<string, string>>, int} */
    private function cashflowByCurrency(Collection $settled, Collection $upcoming, CarbonImmutable $date): array
    {
        $reader = app(TransactionCurrencyReader::class);
        $values = [];
        $unknown = 0;
        $fields = ['income_total', 'expense_total', 'income_today_total', 'expense_today_total', 'upcoming_income_total', 'upcoming_expense_total'];
        foreach ($settled->concat($upcoming) as $transaction) {
            $currency = $reader->historical($transaction);
            if ($currency === 'UNKNOWN') {
                $unknown++;
                continue;
            }
            $values[$currency] ??= array_fill_keys($fields, BigDecimal::zero());
            $field = match ($transaction->type) {
                TransactionType::Income->value => 'income_total',
                TransactionType::Expense->value => 'expense_total',
                TransactionType::UpcomingIncome->value => 'upcoming_income_total',
                TransactionType::UpcomingExpense->value => 'upcoming_expense_total',
            };
            $amount = (string) $transaction->getRawOriginal('amount');
            $values[$currency][$field] = $values[$currency][$field]->plus($amount);
            if (in_array($field, ['income_total', 'expense_total'], true) && $transaction->transaction_date?->toDateString() === $date->toDateString()) {
                $todayField = str_replace('_total', '_today_total', $field);
                $values[$currency][$todayField] = $values[$currency][$todayField]->plus($amount);
            }
        }
        if ($values === [] && $unknown === 0) $values[strtoupper((string) config('finmanage.currency', 'VND'))] = array_fill_keys($fields, BigDecimal::zero());
        ksort($values);
        foreach ($values as &$totals) {
            $totals['balance'] = $totals['income_total']->minus($totals['expense_total']);
            $totals = array_map(fn (BigDecimal $amount): string => (string) $amount->toScale(3), $totals);
        }
        return [$values, $unknown];
    }

    /** @return array{array<string, array<int, array<string, string>>>, int} */
    private function trendsByCurrency(User $user, FinanceContext $context, CarbonImmutable $firstMonth, int $months): array
    {
        $transactions = Transaction::query()->withinHistoricalCategoryScope($user, $context)
            ->where('status', 'settled')->whereIn('type', [TransactionType::Income->value, TransactionType::Expense->value])
            ->whereDate('transaction_date', '>=', $firstMonth->toDateString())
            ->whereDate('transaction_date', '<=', $firstMonth->addMonths($months - 1)->endOfMonth()->toDateString())
            ->get(['type', 'amount', 'currency_snapshot', 'transaction_date']);
        $reader = app(TransactionCurrencyReader::class);
        $groups = $transactions->groupBy(fn (Transaction $transaction): string => $reader->historical($transaction));
        $unknown = $groups->get('UNKNOWN', collect())->count();
        $result = [];
        foreach ($groups as $currency => $items) {
            if ($currency === 'UNKNOWN') continue;
            $result[$currency] = collect(range(0, $months - 1))->map(function (int $offset) use ($firstMonth, $items): array {
                $month = $firstMonth->addMonths($offset);
                $selected = $items->filter(fn (Transaction $transaction): bool => $transaction->transaction_date->format('Y-m') === $month->format('Y-m'));
                $sum = fn (string $type): BigDecimal => $selected->where('type', $type)->reduce(
                    fn (BigDecimal $total, Transaction $transaction): BigDecimal => $total->plus((string) $transaction->getRawOriginal('amount')), BigDecimal::zero());
                $income = $sum(TransactionType::Income->value);
                $expense = $sum(TransactionType::Expense->value);
                return ['month' => $month->format('Y-m'), 'income' => (string) $income->toScale(3),
                    'expense' => (string) $expense->toScale(3), 'balance' => (string) $income->minus($expense)->toScale(3)];
            })->all();
        }
        ksort($result);
        return [$result, $unknown];
    }

    /**
     * @param  Collection<int, Transaction>  $transactions
     * @return Collection<int, array<string, string>>
     */
    private function categoryBreakdown(Collection $transactions, TransactionType $type): Collection
    {
        $reader = app(TransactionCurrencyReader::class);
        return $transactions
            ->where('type', $type->value)
            ->filter(fn (Transaction $transaction): bool => $reader->historical($transaction) !== 'UNKNOWN')
            ->groupBy(fn (Transaction $transaction): string => ($transaction->subCategory?->category?->name ?? __('lang.other')).'|'.$reader->historical($transaction))
            ->map(fn (Collection $items): array => [
                'category' => $items->first()->subCategory?->category?->name ?? __('lang.other'),
                'currency' => $reader->historical($items->first()),
                'amount' => (string) $items->reduce(fn (BigDecimal $sum, Transaction $item): BigDecimal => $sum->plus((string) $item->getRawOriginal('amount')), BigDecimal::zero())->toScale(3),
            ])
            ->sortBy('category')
            ->values();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function latestTransactions(User $user, FinanceContext $context, TransactionType $type): Collection
    {
        return Transaction::query()
            ->withinHistoricalCategoryScope($user, $context)
            ->where('type', $type->value)
            ->where('status', 'settled')
            ->with(['account', 'subCategory.category'])
            ->latest('transaction_date')
            ->latest('id')
            ->limit(5)
            ->get()
            ->map(fn (Transaction $transaction): array => [
                'id' => $transaction->id,
                'name' => $transaction->name,
                'amount' => $transaction->amount,
                'currency' => app(TransactionCurrencyReader::class)->historical($transaction),
                'transaction_date' => $transaction->transaction_date?->toDateString(),
                'account' => $transaction->account?->name,
                'category' => $transaction->subCategory?->category?->name,
                'sub_category' => $transaction->subCategory?->name,
            ]);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function calendarPreview(User $user, FinanceContext $context, string $start, string $end): Collection
    {
        return Transaction::query()
            ->withinCategoryScope($user, $context)
            ->with(['account', 'subCategory.category'])
            ->whereEffectiveDate('>=', $start)
            ->whereEffectiveDate('<=', $end)
            ->orderByEffectiveDate()->orderBy('id')
            ->get()
            ->map(fn (Transaction $transaction): array => [
                'id' => $transaction->id,
                'title' => $transaction->name,
                'date' => $transaction->effectiveDate()?->toDateString(),
                'type' => $transaction->type,
                'amount' => $transaction->amount,
                'account' => $transaction->account?->name,
                'category' => $transaction->subCategory?->category?->name,
                'sub_category' => $transaction->subCategory?->name,
            ]);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function budgetUsage(User $user, FinanceContext $context, string $start, string $end): Collection
    {
        return Budget::query()
            ->forFinanceScope($context->financeScopeId())
            ->whereIn('sub_category_id', app(CategoryScopeService::class)->includingArchived()->forUser($user, $context)->allowedSubCategoryIds())
            ->whereDate('period_start', $start)
            ->with('subCategory.category')
            ->get()
            ->map(function (Budget $budget) use ($user, $context, $start, $end): array {
                $transactions = Transaction::query()
                    ->withinHistoricalCategoryScope($user, $context)
                    ->where('type', TransactionType::Expense->value)
                    ->where('status', 'settled')
                    ->where('sub_category_id', $budget->sub_category_id)
                    ->whereDate('transaction_date', '>=', $start)
                    ->whereDate('transaction_date', '<=', $end)
                    ->get(['amount', 'currency_snapshot']);
                $progress = app(\App\Services\Finance\BudgetProgress::class)->calculate($budget, $transactions);

                return [
                    'id' => $budget->id,
                    'name' => $budget->subCategory->name,
                    'category' => $budget->subCategory->category->name,
                    'amount' => $budget->amount,
                    ...$progress,
                ];
            });
    }

    /**
     * @return array<string, mixed>
     */
    private function projectOverview(User $user): array
    {
        $projects = app(ProjectAccessService::class)->accessibleProjects($user);
        $totals = [];
        $transactionProjects = 0;
        $unknownCurrencyCount = 0;
        $topProjects = collect();
        $recentTransactions = collect();
        $permissionContext = app(PermissionTeamContext::class);
        $projectTransactionQuery = app(ProjectTransactionQuery::class);
        $categoryScopeService = app(CategoryScopeService::class);

        foreach ($projects as $project) {
            $projectUser = $user->fresh() ?? $user;
            $canViewProjectTransactions = $permissionContext->runForProject(
                $project,
                fn (): bool => $projectUser->can('transactions.view'),
            );

            if (! $canViewProjectTransactions) {
                continue;
            }

            $transactionProjects++;
            $projectSummary = $projectTransactionQuery->handle($projectUser, $project);
            $unknownCurrencyCount += $projectSummary['unknown_currency_count'];
            foreach ($projectSummary['summary_by_currency'] as $currency => $summary) {
                $projectIncome = BigDecimal::of($summary['income_total']);
                $projectExpense = BigDecimal::of($summary['expense_total']);
                $totals[$currency] ??= ['income_total' => BigDecimal::zero(), 'expense_total' => BigDecimal::zero()];
                $totals[$currency]['income_total'] = $totals[$currency]['income_total']->plus($projectIncome);
                $totals[$currency]['expense_total'] = $totals[$currency]['expense_total']->plus($projectExpense);
                if ($project->status === 'active') {
                    $topProjects->push([
                        'id' => $project->id,
                        'name' => $project->name,
                        'code' => $project->code,
                        'status' => $project->status,
                        'color' => $project->color,
                        'currency' => $currency,
                        'income_total' => (string) $projectIncome->toScale(3),
                        'expense_total' => (string) $projectExpense->toScale(3),
                        'net_total' => (string) $projectIncome->minus($projectExpense)->toScale(3),
                        'activity_total' => (string) $projectIncome->abs()->plus($projectExpense->abs())->toScale(3),
                    ]);
                }
            }

            $allowedSubCategoryIds = $categoryScopeService
                ->includingArchived()->forUser($projectUser, FinanceContext::project($project))
                ->allowedSubCategoryIds();
            $projectRecentTransactions = Transaction::query()
                ->forProject($project)
                ->with(['account', 'subCategory.category'])
                ->tap(fn (Builder $query): Builder => $this->applyProjectCategoryScope($query, $allowedSubCategoryIds))
                ->orderByEffectiveDate('desc')
                ->latest('id')
                ->limit(5)
                ->get()
                ->map(fn (Transaction $transaction): array => [
                    'id' => $transaction->id,
                    'project_id' => $project->id,
                    'project_name' => $project->name,
                    'project_code' => $project->code,
                    'name' => $transaction->name,
                    'type' => $transaction->type,
                    'amount' => $transaction->amount,
                    'currency' => app(TransactionCurrencyReader::class)->historical($transaction),
                    'transaction_date' => $transaction->transaction_date?->toDateString(),
                    'display_date' => $transaction->effectiveDate()?->toDateString(),
                    'account' => $transaction->account?->name,
                    'project_category' => $this->projectTransactionCategoryLabel($transaction),
                ]);
            $recentTransactions = $recentTransactions->merge($projectRecentTransactions);
        }

        if ($totals === [] && $unknownCurrencyCount === 0) {
            $totals[(string) config('finmanage.currency', 'VND')] = ['income_total' => BigDecimal::zero(), 'expense_total' => BigDecimal::zero()];
        }
        ksort($totals);
        $summaries = [];
        foreach ($totals as $currency => $values) {
            $values['net_total'] = $values['income_total']->minus($values['expense_total']);
            $summaries[$currency] = array_map(fn (BigDecimal $value): string => (string) $value->toScale(3), $values);
        }
        $single = $unknownCurrencyCount === 0 && count($summaries) === 1 ? reset($summaries) : null;

        return [
            'total_projects' => $projects->count(),
            'active_projects' => $projects->where('status', 'active')->count(),
            'transaction_projects' => $transactionProjects,
            'income_total' => $single['income_total'] ?? null,
            'expense_total' => $single['expense_total'] ?? null,
            'net_total' => $single['net_total'] ?? null,
            'summary_by_currency' => $summaries,
            'unknown_currency_count' => $unknownCurrencyCount,
            'top_projects' => $topProjects
                ->groupBy('currency')
                ->sortKeys()
                ->flatMap(fn (Collection $rows) => $rows
                    ->sort(fn (array $a, array $b): int => BigDecimal::of($b['activity_total'])->compareTo($a['activity_total']))
                    ->take(5))
                ->values(),
            'recent_transactions' => $recentTransactions
                ->sortByDesc(fn (array $row): string => sprintf('%s-%012d', $row['display_date'] ?? '', (int) $row['id']))
                ->take(6)
                ->values(),
        ];
    }

    /**
     * @param  list<int>  $allowedSubCategoryIds
     */
    private function applyProjectCategoryScope(Builder $query, array $allowedSubCategoryIds): Builder
    {
        if ($allowedSubCategoryIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('sub_category_id', $allowedSubCategoryIds);
    }

    private function projectTransactionCategoryLabel(Transaction $transaction): ?string
    {
        $subCategory = $transaction->subCategory;

        if (! $subCategory) {
            return null;
        }

        return collect([$subCategory->category?->name, $subCategory->name])
            ->filter()
            ->implode(' / ');
    }
}
