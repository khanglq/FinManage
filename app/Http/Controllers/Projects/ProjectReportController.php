<?php

namespace App\Http\Controllers\Projects;

use App\Contracts\Auth\PermissionProvider;
use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Infrastructure\Auth\CategoryScopeSnapshotLock;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\TransactionCurrencyReader;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProjectReportController extends Controller
{
    public function __construct(private readonly CategoryScopeService $categoryScopeService) {}

    public function hub(Request $request, Project $project): Response
    {
        return Inertia::render('Projects/ReportHub', [
            'project' => ['id' => $project->id, 'name' => $project->name, 'code' => $project->code, 'status' => $project->status],
            'can_view_transactions' => $this->can($request, $project, 'transactions.view'),
            'can_view_accounts' => $this->can($request, $project, 'accounts.view'),
            'can_view_budgets' => $this->can($request, $project, 'budgets.view'),
        ]);
    }

    private function reportType(string $kind): ?string
    {
        return match ($kind) {
            'all' => null,
            'income', 'expense' => $kind,
            'upcoming-income' => 'upcoming_income',
            'upcoming-expense' => 'upcoming_expense',
            default => abort(404),
        };
    }

    public function transactionReport(Request $request, Project $project, string $kind): Response
    {
        $type = $this->reportType($kind);
        $filters = $this->filters($request, $project);
        if ($kind !== 'all') unset($filters['type']);
        $items = $this->transactions($request, $project, $filters, $type);
        $known = $items->filter(fn (Transaction $item): bool => $this->currency($item) !== 'UNKNOWN');
        $canAccounts = $this->can($request, $project, 'accounts.view');
        $base = '/projects/'.rawurlencode($project->code).'/reports';
        return Inertia::render('Personal/TransactionReport', [
            'report_key' => $kind, 'base_path' => $base.'/transactions', 'hub_path' => $base.'/hub',
            'can_export' => $this->can($request, $project, 'reports.export'), 'can_view_accounts' => $canAccounts,
            'filters' => $filters,
            'items' => $items->map(fn (Transaction $item): array => [
                'id' => $item->id, 'name' => $item->name, 'type' => $item->type, 'status' => $item->status,
                'date' => $item->effectiveDate()?->toDateString(), 'account' => $canAccounts ? $item->account?->name : null,
                'category' => $item->subCategory?->category?->name, 'sub_category' => $item->subCategory?->name,
                'amount' => (string) $item->amount, 'currency' => $this->currency($item),
            ])->values(),
            'summary_by_currency' => $known->groupBy(fn (Transaction $item): string => $this->currency($item))
                ->sortKeys()->map(fn (Collection $rows): array => $this->summary($rows))->all(),
            'unknown_currency_count' => $items->count() - $known->count(),
            'accounts' => $canAccounts ? Account::query()->forFinanceScope($project->finance_scope_id)->orderBy('name')->get(['id', 'name']) : [],
            'sub_categories' => $this->categoryScopeService->includingArchived()->allowedSubCategories($request->user(), FinanceContext::project($project)),
        ]);
    }

    public function transactionExport(Request $request, Project $project, string $kind): StreamedResponse
    {
        $this->reportType($kind);
        return $this->exportReport($request, $project, $kind);
    }

    public function accounts(Request $request, Project $project): Response
    {
        $filters = $this->filters($request, $project);
        $base = '/projects/'.rawurlencode($project->code).'/reports';
        return Inertia::render('Personal/AccountReport', [
            'filters' => $filters, 'rows' => $this->accountRows($request, $project, $filters),
            'report_path' => $base.'/accounts', 'hub_path' => $base.'/hub',
            'can_export' => $this->can($request, $project, 'reports.export'), 'restricted_scope' => true,
        ]);
    }

    public function accountExport(Request $request, Project $project): StreamedResponse
    {
        return $this->exportReport($request, $project, null, true);
    }

    private function accountRows(Request $request, Project $project, array $filters): Collection
    {
        $items = $this->transactions($request, $project, $filters)->groupBy('account_id');
        return Account::withTrashed()->forFinanceScope($project->finance_scope_id)
            ->when($filters['account_id'] ?? null, fn ($query, $id) => $query->whereKey($id))
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'currency', 'deleted_at'])
            ->flatMap(function (Account $account) use ($items): Collection {
                $groups = ($items->get($account->id) ?? collect())->groupBy(fn (Transaction $item): string => $this->currency($item));
                if ($groups->isEmpty()) $groups->put(strtoupper(trim((string) $account->currency)) ?: 'UNKNOWN', collect());
                return $groups->sortKeys()->map(function (Collection $group, string $currency) use ($account): array {
                    return ['id' => $account->id, 'name' => $account->name, 'archived' => $account->trashed(), 'currency' => $currency,
                        ...($currency === 'UNKNOWN' ? ['income_total' => null, 'expense_total' => null, 'net_total' => null,
                            'upcoming_income_total' => null, 'upcoming_expense_total' => null] : $this->summary($group)),
                        'transaction_count' => $group->count()];
                })->values();
            })->values();
    }

    public function analysis(Request $request, Project $project, string $view): Response
    {
        abort_unless(in_array($view, ['monthly', 'income-vs-expense', 'categories'], true), 404);
        return $this->index($request, $project, $view);
    }

    public function index(Request $request, Project $project, string $view = 'overview'): Response
    {
        $filters = $this->filters($request, $project);
        $transactions = $this->transactions($request, $project, $filters);
        $known = $transactions->filter(fn (Transaction $transaction): bool => $this->currency($transaction) !== 'UNKNOWN');
        $unknownCount = $transactions->count() - $known->count();
        $groups = $known->groupBy(fn (Transaction $transaction): string => $this->currency($transaction));
        if ($transactions->isEmpty() && $project->financeScope?->currency_code) {
            $groups->put($project->financeScope->currency_code, collect());
        }
        $summaries = $groups->sortKeys()->map(fn (Collection $items): array => $this->summary($items))->all();

        return Inertia::render('Projects/Reports', [
            'report_view' => $view,
            'can_view_transactions' => $this->can($request, $project, 'transactions.view'),
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'code' => $project->code,
                'status' => $project->status,
            ],
            'unknown_currency_count' => $unknownCount,
            'summary' => $unknownCount === 0 && count($summaries) === 1 ? reset($summaries) : null,
            'summary_by_currency' => $summaries,
            'project_category_rows' => $this->categoryRows($known, 'subCategory'),
            'monthly_rows' => $known->filter(fn (Transaction $transaction): bool => $transaction->effectiveDate() !== null)
                ->groupBy(fn (Transaction $transaction): string => $transaction->effectiveDate()->format('Y-m').'|'.$this->currency($transaction))
                ->sortKeys()
                ->map(fn (Collection $items): array => [
                    'month' => $items->first()->effectiveDate()->format('Y-m'),
                    'currency' => $this->currency($items->first()),
                    ...$this->summary($items),
                ])->values(),
            'filters' => $filters,
            'accounts' => $this->can($request, $project, 'accounts.view')
                ? Account::query()->forFinanceScope($project->finance_scope_id)->orderBy('name')->get(['id', 'name']) : [],
            'sub_categories' => $this->categoryScopeService->includingArchived()->allowedSubCategories($request->user(), FinanceContext::project($project)),
            'can_export' => $this->can($request, $project, 'reports.export'),
        ]);
    }

    public function export(Request $request, Project $project): StreamedResponse
    {
        return $this->exportReport($request, $project);
    }

    private function exportReport(Request $request, Project $project, ?string $kind = null, bool $accountReport = false): StreamedResponse
    {
        return response()->streamDownload(function () use ($request, $project, $kind, $accountReport): void {
            DB::transaction(function () use ($request, $project, $kind, $accountReport): void {
                $currentProject = Project::query()->findOrFail($project->id);
                $scopeId = (int) $currentProject->finance_scope_id;
                $parentId = (int) FinanceScope::query()->whereKey($scopeId)->value('parent_scope_id');
                abort_unless($scopeId > 0 && $parentId > 0, 404);
                $ids = array_values(array_unique([$scopeId, $parentId]));
                sort($ids, SORT_NUMERIC);
                foreach ($ids as $id) FinanceScope::query()->lockForUpdate()->findOrFail($id);
                $scope = FinanceScope::query()->findOrFail($scopeId);
                abort_unless((int) $scope->parent_scope_id === $parentId, 409);
                $actor = User::query()->whereKey($request->user()?->id)->where('status', 'active')->lockForUpdate()->first();
                abort_unless($actor && FinanceScopeMember::query()->where('finance_scope_id', $scopeId)
                    ->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->exists(), 404);
                $permission = app(ScopedPermissionReadLock::class);
                abort_unless($permission->allows($actor, $scope, 'reports.categories.view')
                    && $permission->allows($actor, $scope, 'reports.export'), 403);
                if ($kind !== null) abort_unless($permission->allows($actor, $scope, 'transactions.view'), 403);
                if ($accountReport) abort_unless($permission->allows($actor, $scope, 'accounts.view'), 403);
                abort_if($scope->active_change_id !== null, 409, __('lang.scope_change_in_progress'));
                app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($actor, $scopeId);
                abort_unless(app(CategoryScopeSnapshotLock::class)->matches($scopeId), 409);
                $currentProject->setRelation('financeScope', $scope);
                $request->setUserResolver(fn () => $actor);
                $filters = $this->filters($request, $currentProject);
                if ($accountReport) {
                    $output = fopen('php://output', 'wb');
                    fputcsv($output, [__('lang.account'), __('lang.currency'), __('lang.income'), __('lang.expense'), __('lang.net_total'), __('lang.upcoming_income'), __('lang.upcoming_expense'), __('lang.transactions')], escape: '');
                    foreach ($this->accountRows($request, $currentProject, $filters) as $row) {
                        fputcsv($output, [$this->csvText($row['name']), $row['currency'], $row['income_total'] ?? '', $row['expense_total'] ?? '',
                            $row['net_total'] ?? '', $row['upcoming_income_total'] ?? '', $row['upcoming_expense_total'] ?? '', $row['transaction_count']], escape: '');
                    }
                    fclose($output);
                    return;
                }
                if ($kind !== null && $kind !== 'all') unset($filters['type']);
                $items = $this->transactions($request, $currentProject, $filters, $kind === null ? null : $this->reportType($kind));
                if ($kind !== null) {
                    $canAccounts = $permission->allows($actor, $scope, 'accounts.view');
                    $output = fopen('php://output', 'wb');
                    fputcsv($output, ['ID', __('lang.date'), __('lang.name'), __('lang.type'), __('lang.status'),
                        __('lang.account'), __('lang.category'), __('lang.sub_category'), __('lang.amount'), __('lang.currency')], escape: '');
                    foreach ($items as $item) {
                        fputcsv($output, [$item->id, $item->effectiveDate()?->toDateString(), $this->csvText($item->name),
                            __('lang.'.$item->type), match ($item->status) { 'settled' => __('lang.status_settled'), 'pending' => __('lang.status_pending'), 'upcoming' => __('lang.upcoming') },
                            $canAccounts ? $this->csvText($item->account?->name) : '', $this->csvText($item->subCategory?->category?->name),
                            $this->csvText($item->subCategory?->name), $item->amount, $this->currency($item)], escape: '');
                    }
                    fclose($output);
                    return;
                }
                $section = $request->validate(['report_section' => ['nullable', Rule::in(['monthly', 'income-vs-expense'])]])['report_section'] ?? null;
                if ($section !== null) {
                    $eligible = $items->filter(fn (Transaction $item): bool => $item->effectiveDate() !== null
                        && ($section !== 'income-vs-expense' || in_array($item->type, ['income', 'expense'], true)));
                    $output = fopen('php://output', 'wb');
                    fputcsv($output, [__('lang.month'), __('lang.income'), __('lang.expense'), __('lang.net_total'),
                        __('lang.upcoming_income'), __('lang.upcoming_expense'), __('lang.currency'), __('lang.transactions')], escape: '');
                    foreach ($eligible->groupBy(fn (Transaction $item): string => $item->effectiveDate()->format('Y-m').'|'.$this->currency($item))->sortKeys() as $group) {
                        $first = $group->first();
                        $currency = $this->currency($first);
                        $totals = $currency === 'UNKNOWN' ? null : $this->summary($group);
                        fputcsv($output, [$first->effectiveDate()->format('Y-m'), $totals['income_total'] ?? '', $totals['expense_total'] ?? '',
                            $totals['net_total'] ?? '', $totals['upcoming_income_total'] ?? '', $totals['upcoming_expense_total'] ?? '',
                            $currency, $totals['transactions_count'] ?? $group->count()], escape: '');
                    }
                    fclose($output);
                    return;
                }
                $known = $items->filter(fn (Transaction $item): bool => $this->currency($item) !== 'UNKNOWN');
                $rows = $this->categoryRows($known, 'subCategory');
                $output = fopen('php://output', 'wb');
                fputcsv($output, [__('lang.category'), __('lang.sub_category'), __('lang.income'), __('lang.expense'),
                    __('lang.upcoming_income'), __('lang.upcoming_expense'), __('lang.currency'), __('lang.transactions')], escape: '');
                foreach ($rows as $row) {
                    fputcsv($output, [$this->csvText($row['category']), $this->csvText($row['sub_category']),
                        $row['income_total'], $row['expense_total'], $row['upcoming_income_total'], $row['upcoming_expense_total'],
                        $row['currency'], $row['transactions_count']], escape: '');
                }
                $unknown = $items->filter(fn (Transaction $item): bool => $this->currency($item) === 'UNKNOWN')
                    ->groupBy('sub_category_id');
                foreach ($unknown as $group) {
                    $first = $group->first();
                    fputcsv($output, [$this->csvText($first->subCategory?->category?->name),
                        $this->csvText($first->subCategory?->name), '', '', '', '', 'UNKNOWN', $group->count()], escape: '');
                }
                fclose($output);
            });
        }, 'project-report.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function csvText(?string $value): string
    {
        $value ??= '';

        return preg_match('/^[\s\x00-\x1f]*[=+@\-]/u', $value) ? "'".$value : $value;
    }

    private function filters(Request $request, Project $project): array
    {
        $ids = $this->categoryScopeService->includingArchived()->forUser($request->user(), FinanceContext::project($project))->allowedSubCategoryIds();
        return $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'type' => ['nullable', Rule::in(['income', 'expense'])],
            'account_id' => $this->can($request, $project, 'accounts.view')
                ? ['nullable', 'integer', Rule::exists('accounts', 'id')->where('finance_scope_id', $project->finance_scope_id)]
                : ['prohibited'],
            'sub_category_id' => ['nullable', 'integer', Rule::in($ids)],
            'report_currency' => ['nullable', 'regex:/^[A-Z]{3}$/'],
        ], [], [
            'date_from' => __('lang.date_from'), 'date_to' => __('lang.date_to'),
            'type' => __('lang.type'), 'account_id' => __('lang.account'),
            'sub_category_id' => __('lang.sub_category'),
        ]);
    }

    private function can(Request $request, Project $project, string $permission): bool
    {
        return app(PermissionProvider::class)->canInScope($request->user(), $project->financeScope, $permission);
    }

    private function transactions(Request $request, Project $project, array $filters, ?string $exactType = null): Collection
    {
        $context = FinanceContext::project($project);
        return Transaction::query()
            ->forProject($project)
            ->where(function (Builder $query): void {
                $query->where(fn (Builder $actual) => $actual->where('status', 'settled')->whereIn('type', ['income', 'expense']))
                    ->orWhere(fn (Builder $planned) => $planned->whereIn('status', ['pending', 'upcoming'])
                        ->whereIn('type', ['upcoming_income', 'upcoming_expense']));
            })
            ->when($filters['date_from'] ?? null, fn (Builder $query, string $date) => $query->whereEffectiveDate('>=', $date))
            ->when($filters['date_to'] ?? null, fn (Builder $query, string $date) => $query->whereEffectiveDate('<=', $date))
            ->when($filters['type'] ?? null, fn (Builder $query, string $type) => $query->whereIn('type', [$type, 'upcoming_'.$type]))
            ->when($exactType, fn (Builder $query, string $type) => $query->where('type', $type))
            ->when($filters['account_id'] ?? null, fn (Builder $query, $id) => $query->where('account_id', $id))
            ->when($filters['sub_category_id'] ?? null, fn (Builder $query, $id) => $query->where('sub_category_id', $id))
            ->when($filters['report_currency'] ?? null, fn (Builder $query, string $currency) => $query->whereRaw('UPPER(TRIM(currency_snapshot)) = ?', [$currency]))
            ->tap(fn (Builder $query) => $this->categoryScopeService->includingArchived()
                ->applyToTransactions($query, $request->user(), $context))
            ->with(['account', 'subCategory.category'])
            ->orderByEffectiveDate()
            ->orderBy('id')
            ->get();
    }

    private function summary(Collection $transactions): array
    {
        $incomeTotal = BigDecimal::zero();
        $expenseTotal = BigDecimal::zero();
        $upcomingIncome = BigDecimal::zero();
        $upcomingExpense = BigDecimal::zero();
        $settledCount = 0;
        foreach ($transactions as $transaction) {
            if ($transaction->type === 'income') {
                $incomeTotal = $incomeTotal->plus($transaction->amount);
                $settledCount++;
            } elseif ($transaction->type === 'expense') {
                $expenseTotal = $expenseTotal->plus($transaction->amount);
                $settledCount++;
            } elseif ($transaction->type === 'upcoming_income') {
                $upcomingIncome = $upcomingIncome->plus($transaction->amount);
            } elseif ($transaction->type === 'upcoming_expense') {
                $upcomingExpense = $upcomingExpense->plus($transaction->amount);
            }
        }

        return [
            'income_total' => (string) $incomeTotal->toScale(3),
            'expense_total' => (string) $expenseTotal->toScale(3),
            'net_total' => (string) $incomeTotal->minus($expenseTotal)->toScale(3),
            'upcoming_income_total' => (string) $upcomingIncome->toScale(3),
            'upcoming_expense_total' => (string) $upcomingExpense->toScale(3),
            'transactions_count' => $settledCount,
        ];
    }

    private function categoryRows(Collection $transactions, string $relation): Collection
    {
        return $transactions
            ->filter(fn (Transaction $transaction): bool => $transaction->{$relation} !== null)
            ->groupBy(fn (Transaction $transaction): string => $transaction->{$relation}->id.'|'.$this->currency($transaction))
            ->map(function (Collection $items) use ($relation): array {
                /** @var Transaction $first */
                $first = $items->first();
                $subCategory = $first->{$relation};
                $totals = $this->summary($items);

                return [
                    'sub_category_id' => $subCategory->id,
                    'currency' => $this->currency($first),
                    'category' => $subCategory->category?->name,
                    'sub_category' => $subCategory->name,
                    ...$totals,
                ];
            })
            ->sortBy(fn (array $row): string => ($row['category'] ?? '').'|'.($row['sub_category'] ?? ''))
            ->values();
    }

    private function currency(Transaction $transaction): string
    {
        return app(TransactionCurrencyReader::class)->historical($transaction);
    }
}
