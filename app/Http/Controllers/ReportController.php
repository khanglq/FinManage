<?php

namespace App\Http\Controllers;

use App\Enums\FinanceScopeType;
use App\Enums\TransactionType;
use App\Finance\FinanceContext;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\Transaction;
use App\Queries\CommonCategoryReportQuery;
use App\Queries\TransactionReportQuery;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\TransactionCurrencyReader;
use Illuminate\Support\Collection;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    private const REPORTS = [
        ['key' => 'transactions', 'title_key' => 'reports_hub_transactions', 'href' => '/reports/transactions', 'permission' => 'reports.transactions.view'],
        ['key' => 'income', 'title_key' => 'reports_hub_income', 'href' => '/reports/income', 'permission' => 'reports.transactions.view'],
        ['key' => 'expense', 'title_key' => 'reports_hub_expense', 'href' => '/reports/expense', 'permission' => 'reports.transactions.view'],
        ['key' => 'upcoming-income', 'title_key' => 'reports_hub_upcoming_income', 'href' => '/reports/upcoming-income', 'permission' => 'reports.transactions.view'],
        ['key' => 'upcoming-expense', 'title_key' => 'reports_hub_upcoming_expense', 'href' => '/reports/upcoming-expense', 'permission' => 'reports.transactions.view'],
        ['key' => 'income-vs-expense', 'title_key' => 'reports_hub_income_vs_expense', 'href' => '/reports/income-vs-expense', 'permission' => 'reports.income-vs-expense.view'],
        ['key' => 'monthly', 'title_key' => 'reports_hub_monthly', 'href' => '/reports/monthly', 'permission' => 'reports.monthly.view'],
        ['key' => 'accounts', 'title_key' => 'reports_hub_accounts', 'href' => '/reports/accounts', 'permission' => 'reports.accounts.view'],
        ['key' => 'categories', 'title_key' => 'reports_hub_common_categories', 'href' => '/reports/categories', 'permission' => 'reports.categories.view'],
        ['key' => 'organization-rollup', 'title_key' => 'reports_hub_organization_rollup', 'href' => '/organizations/default-organization/roll-up-report', 'permission' => 'reports.rollup.view'],
    ];

    public function __construct(private readonly CategoryScopeService $categoryScopeService) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Reports/Index', [
            'reports' => $this->visibleReports($request),
            'reportBasePath' => $this->reportBasePath($request),
        ]);
    }

    public function transactions(Request $request, TransactionReportQuery $query): Response
    {
        return $this->transactionReport($request, $query, [], 'transactions', 'reports_hub_transactions');
    }

    public function income(Request $request, TransactionReportQuery $query): Response
    {
        return $this->transactionReport($request, $query, ['type' => TransactionType::Income->value], 'income', 'reports_hub_income');
    }

    public function expense(Request $request, TransactionReportQuery $query): Response
    {
        return $this->transactionReport($request, $query, ['type' => TransactionType::Expense->value], 'expense', 'reports_hub_expense');
    }

    public function upcomingIncome(Request $request, TransactionReportQuery $query): Response
    {
        return $this->transactionReport($request, $query, ['type' => TransactionType::UpcomingIncome->value], 'upcoming-income', 'reports_hub_upcoming_income');
    }

    public function upcomingExpense(Request $request, TransactionReportQuery $query): Response
    {
        return $this->transactionReport($request, $query, ['type' => TransactionType::UpcomingExpense->value], 'upcoming-expense', 'reports_hub_upcoming_expense');
    }

    public function incomeVsExpense(Request $request): Response
    {
        $year = $this->reportYear($request);
        $transactions = $this->historicalTransactions($request)
            ->whereIn('type', [TransactionType::Income->value, TransactionType::Expense->value])
            ->where('status', 'settled')
            ->whereYear('transaction_date', $year)
            ->with('account')->get();

        $currency = $this->singleReportCurrency($transactions);
        if ($currency === null) {
            return Inertia::render('Reports/IncomeVsExpense', ['year' => $year, 'months' => [], 'currency' => null, 'currency_error' => true, 'reportBasePath' => $this->reportBasePath($request)]);
        }

        $months = collect(range(1, 12))->map(function (int $month) use ($transactions): array {
            $income = $this->sumReportAmounts($transactions
                ->where('type', TransactionType::Income->value)
                ->filter(fn (Transaction $transaction): bool => $transaction->transaction_date->month === $month));
            $expense = $this->sumReportAmounts($transactions
                ->where('type', TransactionType::Expense->value)
                ->filter(fn (Transaction $transaction): bool => $transaction->transaction_date->month === $month));

            return [
                'month' => $month,
                'income' => (string) $income->toScale(3),
                'expense' => (string) $expense->toScale(3),
                'balance' => (string) $income->minus($expense)->toScale(3),
            ];
        });

        return Inertia::render('Reports/IncomeVsExpense', [
            'year' => $year,
            'months' => $months,
            'currency' => $currency,
            'currency_error' => false,
            'reportBasePath' => $this->reportBasePath($request),
        ]);
    }

    public function monthly(Request $request): Response
    {
        $year = $this->reportYear($request);
        $type = $request->string('type')->toString();
        $transactions = $this->historicalTransactions($request)
            ->whereIn('type', [TransactionType::Income->value, TransactionType::Expense->value])
            ->where('status', 'settled')
            ->when(in_array($type, [TransactionType::Income->value, TransactionType::Expense->value], true), fn ($query) => $query->where('type', $type))
            ->whereYear('transaction_date', $year)
            ->with(['subCategory.category', 'account'])
            ->get();

        $currency = $this->singleReportCurrency($transactions);
        if ($currency === null) {
            return Inertia::render('Reports/Monthly', ['year' => $year, 'type' => $type, 'rows' => [], 'currency' => null, 'currency_error' => true, 'reportBasePath' => $this->reportBasePath($request)]);
        }

        $rows = $transactions
            ->groupBy(fn (Transaction $transaction): string => $transaction->type.'|'.($transaction->subCategory?->category?->name ?? __('lang.other')))
            ->map(function ($items, string $key): array {
                [$type, $category] = explode('|', $key, 2);
                $months = collect(range(1, 12))
                    ->mapWithKeys(fn (int $month): array => [
                        $month => (string) $this->sumReportAmounts($items->filter(fn (Transaction $transaction): bool => $transaction->transaction_date->month === $month))->toScale(3),
                    ]);

                return [
                    'type' => $type,
                    'category' => $category,
                    'months' => $months,
                    'total' => (string) $this->sumReportAmounts($items)->toScale(3),
                    'transactions_count' => $items->count(),
                ];
            })
            ->sortBy(fn (array $row): string => $row['type'].'|'.$row['category'])
            ->values();

        return Inertia::render('Reports/Monthly', [
            'year' => $year,
            'type' => $type,
            'rows' => $rows,
            'currency' => $currency,
            'currency_error' => false,
            'reportBasePath' => $this->reportBasePath($request),
        ]);
    }

    public function categories(Request $request, CommonCategoryReportQuery $query): Response
    {
        return Inertia::render('Reports/Categories', [
            ...$query->handle($request->user(), $request->string('scope')->toString(), $this->organizationScope($request)),
            'reportBasePath' => $this->reportBasePath($request),
            'scope_options' => [
                ['value' => 'all_common_classified', 'label_key' => 'report_scope_all_common_classified'],
                ['value' => 'global_only', 'label_key' => 'report_scope_global_only'],
                ['value' => 'project_only', 'label_key' => 'report_scope_project_only'],
            ],
        ]);
    }

    public function redirectToTransactions(): RedirectResponse
    {
        return redirect()->route('reports.transactions');
    }

    public function export(Request $request, string $report): StreamedResponse
    {
        $this->organizationScope($request);
        $permission = $this->permissionForReport($report);

        abort_if($permission === null, 404);
        abort_unless($request->user()->can($permission), 403);

        return match ($report) {
            'accounts' => $this->exportAccounts($request),
            'categories' => $this->exportCategories($request),
            'income-vs-expense' => $this->exportIncomeVsExpense($request),
            'monthly' => $this->exportMonthly($request),
            default => $this->exportTransactions($request, $report),
        };
    }

    /**
     * @param  array<string, mixed>  $forcedFilters
     */
    private function transactionReport(
        Request $request,
        TransactionReportQuery $query,
        array $forcedFilters,
        string $reportKey,
        string $titleKey,
    ): Response {
        $scope = $this->organizationScope($request);
        $context = FinanceContext::organization($scope);
        $filters = [
            ...$request->only(['date_from', 'date_to', 'type', 'account_id', 'sub_category_id', 'search', 'currency']),
            ...$forcedFilters,
        ];

        return Inertia::render('Reports/Transactions', [
            ...$query->handle($request->user(), $filters, historical: true, context: $context),
            'filters' => $filters,
            'title_key' => $titleKey,
            'report_key' => $reportKey,
            'accounts' => Account::query()->forFinanceScope($context->financeScopeId())->orderBy('name')->get(['id', 'name', 'currency']),
            'sub_categories' => $this->categoryScopeService->includingArchived()->allowedSubCategories($request->user(), $context),
            'reportBasePath' => $this->reportBasePath($request),
            'transactionBasePath' => '/organizations/'.rawurlencode($scope->code).'/transactions',
        ]);
    }

    public function accounts(Request $request): Response
    {
        $filters = $this->accountFilters($request);

        return Inertia::render('Reports/Accounts', [
            'accounts' => $this->accountRows($request, $filters),
            'filters' => $filters,
            'accountBasePath' => '/organizations/'.rawurlencode($this->organizationScope($request)->code),
        ]);
    }

    private function accountFilters(Request $request): array
    {
        $validated = $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('date_from') ? ['after_or_equal:date_from'] : [])],
        ]);

        return ['date_from' => $validated['date_from'] ?? null, 'date_to' => $validated['date_to'] ?? null, 'status' => 'settled'];
    }

    private function accountRows(Request $request, array $filters): Collection
    {
        $scope = $this->organizationScope($request);
        return \Illuminate\Support\Facades\DB::transaction(fn () => Account::query()->forFinanceScope($scope->id)->orderBy('name')->get()
            ->map(fn (Account $account): array => [
                'id' => $account->id,
                'name' => $account->name,
                'account_number' => $account->account_number,
                'type' => $account->type,
                'currency' => $account->currency,
                ...$account->reportAmountsFor($request->user(), $filters['date_from'], $filters['date_to'], FinanceContext::organization($scope)),
            ]));
    }

    private function exportAccounts(Request $request): StreamedResponse
    {
        $filters = $this->accountFilters($request);
        $accounts = $this->accountRows($request, $filters);
        $columns = ['name', 'account_number'];
        if ($accounts->contains(fn (array $row) => array_key_exists('opening_balance', $row))) {
            array_push($columns, 'opening_balance', 'current_balance');
        }
        array_push($columns, 'currency', 'visible_movement', 'date_from', 'date_to', 'status');
        $rows = $accounts->map(function (array $account) use ($columns, $filters): array {
            $row = [...$account, ...$filters];
            return array_map(fn (string $column) => $row[$column] ?? null, $columns);
        });

        return $this->streamCsv('finmanage-report-accounts.csv', [$columns, ...$rows->all()]);
    }

    private function exportTransactions(Request $request, string $report): StreamedResponse
    {
        $type = match ($report) {
            'income' => TransactionType::Income->value,
            'expense' => TransactionType::Expense->value,
            'upcoming-income' => TransactionType::UpcomingIncome->value,
            'upcoming-expense' => TransactionType::UpcomingExpense->value,
            default => null,
        };

        $filters = $request->only(['date_from', 'date_to', 'type', 'account_id', 'sub_category_id', 'search', 'currency']);
        if ($type !== null) {
            $filters['type'] = $type;
        }
        $context = FinanceContext::organization($this->organizationScope($request));
        $rows = app(TransactionReportQuery::class)->filtered($request->user(), $filters, historical: true, context: $context)
            ->get()
            ->map(fn (Transaction $transaction): array => [
                $transaction->transaction_date?->toDateString(),
                $transaction->name,
                $transaction->account?->name,
                $transaction->subCategory?->category?->name,
                $transaction->subCategory?->name,
                $transaction->type,
                $transaction->amount,
                app(TransactionCurrencyReader::class)->historical($transaction),
                $transaction->status,
                $transaction->id,
            ]);

        return $this->streamCsv('finmanage-report-'.$report.'.csv', [
            ['transaction_date', 'name', 'account', 'category', 'sub_category', 'type', 'amount', 'currency', 'status', 'id'],
            ...$rows->all(),
        ]);
    }

    private function exportIncomeVsExpense(Request $request): StreamedResponse
    {
        $year = $this->reportYear($request);
        $transactions = $this->historicalTransactions($request)
            ->whereIn('type', [TransactionType::Income->value, TransactionType::Expense->value])
            ->where('status', 'settled')
            ->whereYear('transaction_date', $year)
            ->with('account')->get();

        $currency = $this->singleReportCurrency($transactions);
        abort_if($currency === null, 422, __('lang.report_currency_mixed_unsupported'));

        $rows = collect(range(1, 12))->map(function (int $month) use ($transactions, $currency): array {
            $income = $this->sumReportAmounts($transactions
                ->where('type', TransactionType::Income->value)
                ->filter(fn (Transaction $transaction): bool => $transaction->transaction_date->month === $month));
            $expense = $this->sumReportAmounts($transactions
                ->where('type', TransactionType::Expense->value)
                ->filter(fn (Transaction $transaction): bool => $transaction->transaction_date->month === $month));

            return [
                $month,
                (string) $income->toScale(3),
                (string) $expense->toScale(3),
                (string) $income->minus($expense)->toScale(3),
                $currency,
            ];
        });

        return $this->streamCsv('finmanage-report-income-vs-expense.csv', [
            ['month', 'income', 'expense', 'balance', 'currency'],
            ...$rows->all(),
        ]);
    }

    private function exportMonthly(Request $request): StreamedResponse
    {
        $year = $this->reportYear($request);
        $type = $request->string('type')->toString();
        $transactions = $this->historicalTransactions($request)
            ->whereIn('type', [TransactionType::Income->value, TransactionType::Expense->value])
            ->where('status', 'settled')
            ->when(in_array($type, [TransactionType::Income->value, TransactionType::Expense->value], true), fn ($query) => $query->where('type', $type))
            ->whereYear('transaction_date', $year)
            ->with(['subCategory.category', 'account'])
            ->get();

        $currency = $this->singleReportCurrency($transactions);
        abort_if($currency === null, 422, __('lang.report_currency_mixed_unsupported'));

        $rows = $transactions
            ->groupBy(fn (Transaction $transaction): string => $transaction->type.'|'.($transaction->subCategory?->category?->name ?? __('lang.other')))
            ->map(function ($items, string $key) use ($currency): array {
                [$type, $category] = explode('|', $key, 2);
                $months = collect(range(1, 12))->map(
                    fn (int $month): string => (string) $this->sumReportAmounts($items->filter(fn (Transaction $transaction): bool => $transaction->transaction_date->month === $month))->toScale(3),
                );

                return [
                    $type,
                    $category,
                    ...$months->all(),
                    (string) $this->sumReportAmounts($items)->toScale(3),
                    $currency,
                ];
            })
            ->values();

        return $this->streamCsv('finmanage-report-monthly.csv', [
            ['type', 'category', ...range(1, 12), 'total', 'currency'],
            ...$rows->all(),
        ]);
    }

    private function historicalTransactions(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $context = FinanceContext::organization($this->organizationScope($request));

        return $this->categoryScopeService->includingArchived()->applyToTransactions(Transaction::query(), $request->user(), $context);
    }

    private function reportBasePath(Request $request): string
    {
        return '/organizations/'.rawurlencode($this->organizationScope($request)->code).'/reports';
    }

    private function reportYear(Request $request): int
    {
        if ($request->filled('year')) {
            return (int) $request->integer('year');
        }
        try {
            return app(\App\Services\Scopes\BusinessClock::class)
                ->localInstant($this->organizationScope($request)->business_timezone)->year;
        } catch (\InvalidArgumentException) {
            abort(409, __('lang.business_timezone_unknown'));
        }
    }

    private function organizationScope(Request $request): FinanceScope
    {
        $scope = $request->attributes->get('financeScope');
        abort_unless($scope instanceof FinanceScope && $scope->type === FinanceScopeType::Organization, 404);
        return $scope;
    }

    private function sumReportAmounts(Collection $transactions): BigDecimal
    {
        $sum = BigDecimal::zero();
        foreach ($transactions as $transaction) {
            $sum = $sum->plus((string) $transaction->getRawOriginal('amount'));
        }

        return $sum;
    }

    /** Return null when the data cannot be safely summarized as one currency. */
    private function singleReportCurrency(Collection $transactions): ?string
    {
        if ($transactions->isEmpty()) return strtoupper((string) config('finmanage.currency', 'VND'));
        $reader = app(TransactionCurrencyReader::class);
        $currencies = $transactions->map(fn (Transaction $transaction): string => $reader->historical($transaction));
        if ($currencies->contains('UNKNOWN')) return null;
        $unique = $currencies->unique()->values();

        return $unique->count() === 1 ? $unique->first() : null;
    }

    private function exportCategories(Request $request): StreamedResponse
    {
        $organization = $this->organizationScope($request);
        $actor = $request->user();
        $mode = $request->string('scope')->toString();

        return $this->streamCsv('finmanage-report-common-categories.csv', function () use ($organization, $actor, $mode): array {
            $actor = $actor->fresh();
            $organization = $organization->fresh();
            abort_unless($actor && $organization && $actor->status === 'active', 403);
            abort_unless(\App\Models\User::query()->whereKey($actor->id)->where('status', 'active')->lockForUpdate()->first(), 403);
            abort_unless(\App\Models\FinanceScopeMember::query()->where('finance_scope_id', $organization->id)
                ->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->first(), 403);
            $permissions = app(\App\Infrastructure\Auth\ScopedPermissionReadLock::class);
            abort_unless($permissions->allows($actor, $organization, 'reports.categories.view')
                && $permissions->allows($actor, $organization, 'reports.export'), 403);
            // The report's normal reads may use an older MySQL snapshot than
            // the locking reads above. Do not publish it if Org grants changed.
            $snapshotRoles = app(\App\Contracts\Auth\PermissionProvider::class)->roleIdsForUserInScope($actor, $organization);
            $currentRoles = \Illuminate\Support\Facades\DB::table('model_has_roles')
                ->where('model_type', $actor->getMorphClass())->where('model_id', $actor->id)
                ->where('finance_scope_id', $organization->id)->orderBy('role_id')
                ->lockForUpdate()->pluck('role_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
            abort_if($snapshotRoles !== $currentRoles, 409);
            $grants = \App\Models\RoleCategoryPermission::query()->whereIn('role_id', $currentRoles)->orderBy('id');
            $columns = ['id', 'role_id', 'category_id', 'sub_category_id'];
            $currentGrants = (clone $grants)->lockForUpdate()->get($columns)->toArray();
            $snapshotGrants = (clone $grants)->get($columns)->toArray();
            abort_if($currentGrants !== $snapshotGrants, 409);
            abort_unless(app(\App\Infrastructure\Auth\CategoryScopeSnapshotLock::class)->matches((int) $organization->id), 409);
            $report = app(CommonCategoryReportQuery::class)->handle($actor, $mode, $organization);

            return [
                [
                    'category',
                    'sub_category',
                    'income_total',
                    'expense_total',
                    'net_total',
                    'transactions_count',
                    'global_transactions_count',
                    'project_transactions_count',
                    'projects',
                    'currency',
                ],
                ...$report['rows']->map(fn (array $row): array => [
                    $row['category'],
                    $row['sub_category'],
                    $row['income_total'],
                    $row['expense_total'],
                    $row['net_total'],
                    $row['transactions_count'],
                    $row['global_transactions_count'],
                    $row['project_transactions_count'],
                    collect($row['projects'])->pluck('name')->implode('; '),
                    $row['currency'],
                ])->all(),
            ];
        });
    }

    /**
     * @param  array<int, array<int, mixed>>|\Closure(): array<int, array<int, mixed>>  $rows
     */
    private function streamCsv(string $filename, array|\Closure $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($rows): void {
            $write = function () use ($rows): void {
                $rows = $rows instanceof \Closure ? $rows() : $rows;
                $output = fopen('php://output', 'wb');

                if ($output === false) {
                    return;
                }

                foreach ($rows as $row) {
                    fputcsv($output, $row);
                }

                fclose($output);
            };
            if ($rows instanceof \Closure) {
                \Illuminate\Support\Facades\DB::transaction($write);
            } else {
                $write();
            }
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function visibleReports(Request $request): array
    {
        $reports = array_values(array_filter(
            self::REPORTS,
            function (array $report) use ($request): bool {
                $permissions = $report['permissions'] ?? [$report['permission']];

                foreach ($permissions as $permission) {
                    if (! $request->user()->can($permission)) {
                        return false;
                    }
                }

                return true;
            },
        ));
        $base = '/organizations/'.rawurlencode($this->organizationScope($request)->code);
        foreach ($reports as &$report) {
            $report['href'] = $report['key'] === 'organization-rollup'
                ? $base.'/roll-up-report' : $base.$report['href'];
        }
        unset($report);

        return $reports;
    }

    public function permissionForReport(string $key): ?string
    {
        foreach (self::REPORTS as $report) {
            if ($report['key'] === $key) {
                return $report['permission'] ?? null;
            }
        }

        return null;
    }
}
