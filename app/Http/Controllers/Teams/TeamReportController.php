<?php

namespace App\Http\Controllers\Teams;

use App\Enums\FinanceOperationStatus;
use App\Enums\TeamContributionEntryMode;
use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Teams\Concerns\ReadsTeamSnapshot;
use App\Infrastructure\Auth\CategoryScopeSnapshotLock;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\FinanceScope;
use App\Models\Account;
use App\Models\TeamContribution;
use App\Models\Transaction;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\TransactionCurrencyReader;
use App\Services\Teams\TeamDebtReport;
use App\Services\Teams\TeamCurrencyGuard;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TeamReportController extends Controller
{
    use ReadsTeamSnapshot;

    public function hub(Request $request, FinanceScope $team): Response
    {
        return $this->teamReadSnapshot($request, $team, 'reports.view', function (FinanceScope $current) use ($request): Response {
            return Inertia::render('Teams/ReportHub', [
                'team' => ['id' => $current->id, 'name' => $current->name, 'code' => $current->code],
                'can_view_transactions' => app(ScopedPermissionReadLock::class)->allows($request->user(), $current, 'transactions.view'),
                'can_view_accounts' => app(ScopedPermissionReadLock::class)->allows($request->user(), $current, 'accounts.view'),
                'can_view_contributions' => app(ScopedPermissionReadLock::class)->allows($request->user(), $current, 'teams.contributions.view'),
                'can_view_settlements' => app(ScopedPermissionReadLock::class)->allows($request->user(), $current, 'teams.settlements.view'),
            ]);
        });
    }

    public function accounts(Request $request, FinanceScope $team): Response
    {
        return $this->teamReadSnapshot($request, $team, 'reports.view', function (FinanceScope $current) use ($request): Response {
            $permissions = app(ScopedPermissionReadLock::class);
            abort_unless($permissions->allows($request->user(), $current, 'accounts.view'), 403);
            $filters = $this->filters($request);
            $base = '/teams/'.rawurlencode($current->code).'/reports';
            return Inertia::render('Personal/AccountReport', [
                'filters' => $filters, 'rows' => $this->accountRows($request, $current, $filters),
                'report_path' => $base.'/accounts', 'hub_path' => $base.'/hub',
                'can_export' => $permissions->allows($request->user(), $current, 'reports.export'), 'restricted_scope' => true,
            ]);
        });
    }

    public function accountExport(Request $request, FinanceScope $team): \Symfony\Component\HttpFoundation\Response
    {
        return $this->teamReadSnapshot($request, $team, 'reports.view', function (FinanceScope $current) use ($request) {
            $permissions = app(ScopedPermissionReadLock::class);
            abort_unless($permissions->allows($request->user(), $current, 'accounts.view') && $permissions->allows($request->user(), $current, 'reports.export'), 403);
            $this->filters($request);
            return response()->streamDownload(function () use ($request, $current): void {
                $this->teamReadSnapshot($request, $current, 'reports.view', function (FinanceScope $locked) use ($request) {
                    $permissions = app(ScopedPermissionReadLock::class);
                    abort_unless($permissions->allows($request->user(), $locked, 'accounts.view') && $permissions->allows($request->user(), $locked, 'reports.export'), 403);
                    abort_unless(app(CategoryScopeSnapshotLock::class)->matches((int) $locked->id), 409);
                    $rows = $this->accountRows($request, $locked, $this->filters($request));
                    $out = fopen('php://output', 'wb');
                    fputcsv($out, [__('lang.account'), __('lang.currency'), __('lang.income'), __('lang.expense'), __('lang.net_total'), __('lang.upcoming_income'), __('lang.upcoming_expense'), __('lang.transactions')], escape: '');
                    foreach ($rows as $row) {
                        fputcsv($out, [$this->csvText($row['name']), $row['currency'], $row['income_total'] ?? '', $row['expense_total'] ?? '', $row['net_total'] ?? '', $row['upcoming_income_total'] ?? '', $row['upcoming_expense_total'] ?? '', $row['transaction_count']], escape: '');
                    }
                    fclose($out);
                    return response('');
                });
            }, 'team-account-report.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        });
    }

    private function accountRows(Request $request, FinanceScope $team, array $filters): Collection
    {
        $items = $this->cashflow($request, $team, $filters)->groupBy('account_id');
        return Account::withTrashed()->forFinanceScope($team)->orderBy('name')->orderBy('id')
            ->get(['id', 'name', 'currency', 'deleted_at'])
            ->flatMap(function (Account $account) use ($items): Collection {
                $groups = ($items->get($account->id) ?? collect())->groupBy(fn (Transaction $item): string => $this->currency($item));
                if ($groups->isEmpty()) $groups->put(strtoupper(trim((string) $account->currency)) ?: 'UNKNOWN', collect());
                return $groups->sortKeys()->map(function (Collection $group, string $currency) use ($account): array {
                    return ['id' => $account->id, 'name' => $account->name, 'archived' => $account->trashed(), 'currency' => $currency,
                        ...($currency === 'UNKNOWN' ? ['income_total' => null, 'expense_total' => null, 'net_total' => null,
                            'upcoming_income_total' => null, 'upcoming_expense_total' => null] : $this->transactionTotals($group)),
                        'transaction_count' => $group->count()];
                })->values();
            })->values();
    }

    public function contributionReport(Request $request, FinanceScope $team): Response
    {
        return $this->teamReadSnapshot($request, $team, 'reports.view', function (FinanceScope $current) use ($request): Response {
            $permissions = app(ScopedPermissionReadLock::class);
            abort_unless($permissions->allows($request->user(), $current, 'teams.contributions.view'), 403);
            $filters = $this->contributionFilters($request);
            $base = '/teams/'.rawurlencode($current->code).'/reports';
            return Inertia::render('Teams/ContributionReport', [
                'filters' => $filters, 'rows' => $this->contributionRows($request, $current, $filters),
                'report_path' => $base.'/contributions', 'hub_path' => $base.'/hub',
                'can_export' => $permissions->allows($request->user(), $current, 'reports.export'),
            ]);
        });
    }

    private function contributionRows(Request $request, FinanceScope $team, array $filters): Collection
    {
        $items = $this->contributions($request, $team, $filters)->loadMissing('contributor:id,name');
        return $items->groupBy(fn (TeamContribution $item): string => $item->contributor_user_id.'|'.$item->contributed_at->format('Y-m').'|'.$this->contributionCurrency($item))
            ->sortKeys()->map(function (Collection $group): array {
                $first = $group->first();
                $currency = $this->contributionCurrency($first);
                $summary = $currency === 'UNKNOWN' ? array_fill_keys(['total_amount', 'pending_amount', 'confirmed_amount', 'rejected_amount'], null) : $this->contributionSummary($group);
                return ['contributor' => $first->contributor?->name, 'month' => $first->contributed_at->format('Y-m'), 'currency' => $currency,
                    ...$summary, 'total_count' => $group->count()];
            })->values();
    }

    public function contributionReportExport(Request $request, FinanceScope $team): \Symfony\Component\HttpFoundation\Response
    {
        return $this->teamReadSnapshot($request, $team, 'reports.view', function (FinanceScope $current) use ($request) {
            $permissions = app(ScopedPermissionReadLock::class);
            abort_unless($permissions->allows($request->user(), $current, 'teams.contributions.view') && $permissions->allows($request->user(), $current, 'reports.export'), 403);
            $this->contributionFilters($request);
            return response()->streamDownload(function () use ($request, $current): void {
                $this->teamReadSnapshot($request, $current, 'reports.view', function (FinanceScope $locked) use ($request) {
                    $permissions = app(ScopedPermissionReadLock::class);
                    abort_unless($permissions->allows($request->user(), $locked, 'teams.contributions.view') && $permissions->allows($request->user(), $locked, 'reports.export'), 403);
                    abort_unless(app(CategoryScopeSnapshotLock::class)->matches((int) $locked->id), 409);
                    $rows = $this->contributionRows($request, $locked, $this->contributionFilters($request));
                    $out = fopen('php://output', 'wb');
                    fputcsv($out, [__('lang.member'), __('lang.month'), __('lang.currency'), __('lang.total'), __('lang.team_contribution_status_pending'), __('lang.team_contribution_status_confirmed'), __('lang.team_contribution_status_rejected'), __('lang.team_contribution_count')], escape: '');
                    foreach ($rows as $row) fputcsv($out, [$this->csvText($row['contributor']), $row['month'], $row['currency'], $row['total_amount'] ?? '', $row['pending_amount'] ?? '', $row['confirmed_amount'] ?? '', $row['rejected_amount'] ?? '', $row['total_count']], escape: '');
                    fclose($out);
                    return response('');
                });
            }, 'team-contributions-detail.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        });
    }

    public function settlementReport(Request $request, FinanceScope $team): Response
    {
        return $this->teamReadSnapshot($request, $team, 'reports.view', function (FinanceScope $current) use ($request): Response {
            $permissions = app(ScopedPermissionReadLock::class);
            abort_unless($permissions->allows($request->user(), $current, 'teams.settlements.view'), 403);
            $filters = $this->filters($request);
            $debt = app(TeamDebtReport::class)->forUser($current, $request->user(), true);
            $base = '/teams/'.rawurlencode($current->code).'/reports';
            return Inertia::render('Teams/SettlementReport', [
                'filters' => $filters, 'rows' => $this->settlementRows($debt['rows'] ?? [], $filters),
                'unavailable' => $debt['unavailable'], 'as_of' => now()->toISOString(), 'timezone' => $current->business_timezone,
                'report_path' => $base.'/settlements', 'hub_path' => $base.'/hub',
                'settlements_path' => '/teams/'.rawurlencode($current->code).'/settlements',
                'can_export' => $permissions->allows($request->user(), $current, 'reports.export'),
            ]);
        });
    }

    private function settlementRows(array $rows, array $filters): array
    {
        return collect($rows)->filter(fn (array $row): bool =>
            (! ($filters['date_from'] ?? null) || $row['period_end'] >= $filters['date_from']) &&
            (! ($filters['date_to'] ?? null) || $row['period_start'] <= $filters['date_to']))
            ->sortBy([['period_start', 'desc'], ['member', 'asc']])->values()->all();
    }

    public function settlementReportExport(Request $request, FinanceScope $team): \Symfony\Component\HttpFoundation\Response
    {
        return $this->teamReadSnapshot($request, $team, 'reports.view', function (FinanceScope $current) use ($request) {
            $this->assertDebtExportAllowed($request, $current);
            $this->filters($request);
            return response()->streamDownload(function () use ($request, $current): void {
                $this->teamReadSnapshot($request, $current, 'reports.view', function (FinanceScope $locked) use ($request) {
                    $this->assertDebtExportAllowed($request, $locked);
                    abort_unless(app(CategoryScopeSnapshotLock::class)->matches((int) $locked->id), 409);
                    $debt = app(\App\Services\Auth\PermissionScopeContext::class)->runForScope($locked,
                        fn () => app(TeamDebtReport::class)->forUser($locked, $request->user(), true));
                    abort_if($debt['unavailable'], 409);
                    $rows = $this->settlementRows($debt['rows'] ?? [], $this->filters($request));
                    $out = fopen('php://output', 'wb');
                    fputcsv($out, [__('lang.member'), __('lang.date_from'), __('lang.date_to'), __('lang.status'), __('lang.currency'), __('lang.team_settlement_due'), __('lang.team_settlement_paid'), __('lang.team_settlement_remaining'), __('lang.report_as_of')], escape: '');
                    $asOf = now()->toISOString();
                    foreach ($rows as $row) fputcsv($out, [$this->csvText($row['member']), $row['period_start'], $row['period_end'], $row['status'], $row['currency'], $row['due'], $row['paid'], $row['remaining'], $asOf], escape: '');
                    fclose($out);
                    return response('');
                });
            }, 'team-settlements-report.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        });
    }

    private function reportType(string $kind): ?string
    {
        return match ($kind) {
            'all' => null, 'income', 'expense' => $kind,
            'upcoming-income' => 'upcoming_income', 'upcoming-expense' => 'upcoming_expense',
            default => abort(404),
        };
    }

    private function detailFilters(Request $request, FinanceScope $team): array
    {
        $allowed = app(CategoryScopeService::class)->includingArchived()->forUser($request->user(), FinanceContext::team($team))->allowedSubCategoryIds();
        $canAccounts = app(ScopedPermissionReadLock::class)->allows($request->user(), $team, 'accounts.view');
        return $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'type' => ['nullable', Rule::in(['income', 'expense'])],
            'account_id' => $canAccounts ? ['nullable', 'integer', Rule::exists('accounts', 'id')->where('finance_scope_id', $team->id)] : ['prohibited'],
            'sub_category_id' => ['nullable', 'integer', Rule::in($allowed)],
            'report_currency' => ['nullable', 'regex:/^[A-Z]{3}$/'],
            'report_uncategorized' => ['nullable', Rule::in(['1'])],
        ]);
    }

    public function transactionReport(Request $request, FinanceScope $team, string $kind): Response
    {
        $type = $this->reportType($kind);
        return $this->teamReadSnapshot($request, $team, 'reports.view', function (FinanceScope $current) use ($request, $kind, $type): Response {
            $permissions = app(ScopedPermissionReadLock::class);
            abort_unless($permissions->allows($request->user(), $current, 'transactions.view'), 403);
            $filters = $this->detailFilters($request, $current);
            if ($kind !== 'all') unset($filters['type']);
            $items = $this->cashflow($request, $current, $filters, $type);
            $known = $items->filter(fn (Transaction $item): bool => $this->currency($item) !== 'UNKNOWN');
            $canAccounts = $permissions->allows($request->user(), $current, 'accounts.view');
            $base = '/teams/'.rawurlencode($current->code).'/reports';
            return Inertia::render('Personal/TransactionReport', [
                'report_key' => $kind, 'base_path' => $base.'/transactions', 'hub_path' => $base.'/hub',
                'can_export' => $permissions->allows($request->user(), $current, 'reports.export'), 'can_view_accounts' => $canAccounts,
                'filters' => $filters,
                'items' => $items->map(fn (Transaction $item): array => [
                    'id' => $item->id, 'name' => $item->name, 'type' => $item->type, 'status' => $item->status,
                    'date' => $item->effectiveDate()?->toDateString(), 'account' => $canAccounts ? $item->account?->name : null,
                    'category' => $item->subCategory?->category?->name, 'sub_category' => $item->subCategory?->name,
                    'amount' => (string) $item->amount, 'currency' => $this->currency($item),
                ])->values(),
                'summary_by_currency' => $known->groupBy(fn (Transaction $item): string => $this->currency($item))
                    ->sortKeys()->map(fn (Collection $rows): array => $this->transactionTotals($rows))->all(),
                'unknown_currency_count' => $items->count() - $known->count(),
                'accounts' => $canAccounts ? Account::query()->forFinanceScope($current)->orderBy('name')->get(['id', 'name']) : [],
                'sub_categories' => app(CategoryScopeService::class)->includingArchived()->allowedSubCategories($request->user(), FinanceContext::team($current)),
            ]);
        });
    }

    public function transactionExport(Request $request, FinanceScope $team, string $kind): \Symfony\Component\HttpFoundation\Response
    {
        $type = $this->reportType($kind);
        return $this->teamReadSnapshot($request, $team, 'reports.view', function (FinanceScope $current) use ($request, $kind, $type) {
            $permissions = app(ScopedPermissionReadLock::class);
            abort_unless($permissions->allows($request->user(), $current, 'transactions.view') && $permissions->allows($request->user(), $current, 'reports.export'), 403);
            $this->detailFilters($request, $current);
            return response()->streamDownload(function () use ($request, $current, $kind, $type): void {
                $this->teamReadSnapshot($request, $current, 'reports.view', function (FinanceScope $locked) use ($request, $kind, $type) {
                    $permissions = app(ScopedPermissionReadLock::class);
                    abort_unless($permissions->allows($request->user(), $locked, 'transactions.view') && $permissions->allows($request->user(), $locked, 'reports.export'), 403);
                    abort_unless(app(CategoryScopeSnapshotLock::class)->matches((int) $locked->id), 409);
                    $filters = $this->detailFilters($request, $locked);
                    if ($kind !== 'all') unset($filters['type']);
                    $items = $this->cashflow($request, $locked, $filters, $type);
                    $canAccounts = $permissions->allows($request->user(), $locked, 'accounts.view');
                    $out = fopen('php://output', 'wb');
                    fputcsv($out, ['ID', __('lang.date'), __('lang.name'), __('lang.type'), __('lang.status'), __('lang.account'), __('lang.category'), __('lang.sub_category'), __('lang.amount'), __('lang.currency')], escape: '');
                    foreach ($items as $item) {
                        fputcsv($out, [$item->id, $item->effectiveDate()?->toDateString(), $this->csvText($item->name), __('lang.'.$item->type),
                            match ($item->status) { 'settled' => __('lang.status_settled'), 'pending' => __('lang.status_pending'), 'upcoming' => __('lang.upcoming') },
                            $canAccounts ? $this->csvText($item->account?->name) : '', $this->csvText($item->subCategory?->category?->name),
                            $this->csvText($item->subCategory?->name), $item->amount, $this->currency($item)], escape: '');
                    }
                    fclose($out);
                    return response('');
                });
            }, 'team-transactions-report.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        });
    }

    public function index(Request $request, FinanceScope $team): Response
    {
        return $this->teamReadSnapshot($request, $team, 'reports.view', fn (FinanceScope $current): Response => $this->report($request, $current));
    }

    public function analysis(Request $request, FinanceScope $team, string $view): Response
    {
        abort_unless(in_array($view, ['monthly', 'income-vs-expense', 'categories'], true), 404);
        return $this->teamReadSnapshot($request, $team, 'reports.view', fn (FinanceScope $current): Response => $this->report($request, $current, $view));
    }

    private function report(Request $request, FinanceScope $team, string $view = 'overview'): Response
    {
        $filters = $this->filters($request);
        $contributionFilters = $this->contributionFilters($request);
        $categoryScope = app(CategoryScopeService::class);
        $context = FinanceContext::team($team);
        $transactions = $this->cashflow($request, $team, $filters);
        $knownTransactions = $transactions->filter(fn (Transaction $transaction): bool => $this->currency($transaction) !== 'UNKNOWN');
        $unknownCurrencyCount = $transactions->count() - $knownTransactions->count();
        $groups = $knownTransactions->groupBy(fn (Transaction $transaction): string => $this->currency($transaction));
        $canViewContributions = $request->user()->can('teams.contributions.view');
        $canViewTransactions = app(ScopedPermissionReadLock::class)->allows($request->user(), $team, 'transactions.view');
        $contributions = $canViewContributions ? $this->contributions($request, $team, $contributionFilters) : collect();
        $knownContributions = $contributions->filter(fn (TeamContribution $item): bool => $this->contributionCurrency($item) !== 'UNKNOWN');
        $unknownContributionCount = $contributions->count() - $knownContributions->count();
        $contributionGroups = $knownContributions->groupBy(fn (TeamContribution $item): string => $this->contributionCurrency($item));
        $currencyStatus = null;
        $emptyContributions = $canViewContributions && $contributions->isEmpty();
        if ($transactions->isEmpty() || $emptyContributions) {
            $visible = $categoryScope->includingArchived()
                ->applyToTransactions(Transaction::withTrashed(), $request->user(), $context)->select('id');
            $hidden = Transaction::withTrashed()->where('finance_scope_id', $team->id)
                ->whereNotIn('id', $visible)->exists();
            if (! $hidden && $request->user()->can('accounts.view')) {
                $empty = app(TeamCurrencyGuard::class)->forEmptyTotals($team);
                $currencyStatus = $empty['status'];
                if ($empty['currency'] !== null && $transactions->isEmpty()) {
                    $groups->put($empty['currency'], collect());
                }
                if ($empty['currency'] !== null && $emptyContributions) {
                    $contributionGroups->put($empty['currency'], collect());
                }
            }
        }
        $summaries = $groups->sortKeys()->map(fn (Collection $items): array => $this->transactionTotals($items))->all();
        $contributionSummaries = $contributionGroups->sortKeys()->map(fn (Collection $items): array => $this->contributionSummary($items))->all();

        $categoryRows = $this->categoryRows($knownTransactions);

        $debtReport = app(TeamDebtReport::class)->forUser($team, $request->user());

        return Inertia::render('Teams/Reports', [
            'report_view' => $view,
            'team' => ['id' => $team->id, 'name' => $team->name, 'code' => $team->code],
            'can_view_transactions' => $canViewTransactions,
            'filters' => $filters,
            'contribution_filters' => $contributionFilters,
            'can_view_contributions' => $canViewContributions,
            'can_export_contributions' => $canViewContributions && app(\App\Contracts\Auth\PermissionProvider::class)->canInScope($request->user(), $team, 'reports.export'),
            'can_export_cashflow' => app(\App\Contracts\Auth\PermissionProvider::class)->canInScope($request->user(), $team, 'reports.export'),
            'summary' => $unknownCurrencyCount === 0 && count($summaries) === 1 ? reset($summaries) : null,
            'summary_by_currency' => $summaries,
            'team_currency_status' => $currencyStatus,
            'unknown_currency_count' => $unknownCurrencyCount,
            'debt_summary' => $debtReport['summary'],
            'debt_summary_unavailable' => $debtReport['unavailable'],
            'debt_as_of' => $debtReport['summary'] === null ? null : now('UTC')->toISOString(),
            'debt_timezone' => $debtReport['summary'] === null ? null : $team->business_timezone,
            'can_export_debt' => $debtReport['summary'] !== null
                && app(\App\Contracts\Auth\PermissionProvider::class)->canInScope($request->user(), $team, 'reports.export'),
            'contribution_summary' => $unknownContributionCount === 0 && count($contributionSummaries) === 1 ? reset($contributionSummaries) : null,
            'contribution_summary_by_currency' => $contributionSummaries,
            'unknown_contribution_currency_count' => $unknownContributionCount,
            'category_rows' => $categoryRows,
            'monthly_rows' => $knownTransactions->filter(fn (Transaction $transaction): bool => $transaction->effectiveDate() !== null)
                ->groupBy(fn (Transaction $transaction): string => $transaction->effectiveDate()->format('Y-m').'|'.$this->currency($transaction))
                ->sortKeys()
                ->map(fn (Collection $items): array => [
                    'month' => $items->first()->effectiveDate()->format('Y-m'),
                    'currency' => $this->currency($items->first()),
                    ...$this->transactionTotals($items),
                ])->values(),
            'recent_transactions' => ($canViewTransactions ? $transactions : collect())
                ->sortByDesc(fn (Transaction $transaction): string => $transaction->effectiveDate()?->format('Y-m-d').'-'.str_pad((string) $transaction->id, 12, '0', STR_PAD_LEFT))
                ->take(20)
                ->values()
                ->map(fn (Transaction $transaction): array => [
                    'id' => $transaction->id,
                    'name' => $transaction->name,
                    'type' => $transaction->type,
                    'status' => $transaction->status,
                    'amount' => $transaction->amount,
                    'currency' => $this->currency($transaction),
                    'transaction_date' => $transaction->effectiveDate()?->toDateString(),
                ]),
        ]);
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ], [], ['date_from' => __('lang.date_from'), 'date_to' => __('lang.date_to')]);
    }

    private function contributionFilters(Request $request): array
    {
        return $request->validate([
            'contribution_date_from' => ['nullable', 'date_format:Y-m-d'],
            'contribution_date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:contribution_date_from'],
            'contribution_status' => ['nullable', Rule::in(['pending_confirmation', 'confirmed', 'rejected'])],
        ], [], ['contribution_date_from' => __('lang.date_from'), 'contribution_date_to' => __('lang.date_to'),
            'contribution_status' => __('lang.status')]);
    }

    private function contributions(Request $request, FinanceScope $team, array $filters): Collection
    {
        $categories = app(CategoryScopeService::class)->includingArchived();
        $context = FinanceContext::team($team);
        return TeamContribution::query()->where('finance_scope_id', $team->id)
            ->whereHas('operation.teamInflowLink.transaction', fn ($query) => $categories->applyToTransactions($query, $request->user(), $context))
            ->when($filters['contribution_date_from'] ?? null, fn ($query, $date) => $query->whereDate('contributed_at', '>=', $date))
            ->when($filters['contribution_date_to'] ?? null, fn ($query, $date) => $query->whereDate('contributed_at', '<=', $date))
            ->when($filters['contribution_status'] ?? null, fn ($query, $status) => $query->whereHas('operation', fn ($operation) => $operation->where('status', $status)))
            ->with(['operation:id,status', 'operation.teamInflowLink.transaction.account'])->get();
    }

    private function cashflow(Request $request, FinanceScope $team, array $filters, ?string $exactType = null): Collection
    {
        $query = Transaction::query()->where('finance_scope_id', $team->id)
            ->where(fn (Builder $outer) => $outer
                ->where(fn (Builder $actual) => $actual->where('status', 'settled')->whereIn('type', ['income', 'expense']))
                ->orWhere(fn (Builder $planned) => $planned->whereIn('status', ['pending', 'upcoming'])
                    ->whereIn('type', ['upcoming_income', 'upcoming_expense'])))
            ->when($filters['date_from'] ?? null, fn (Builder $q, string $date) => $q->whereEffectiveDate('>=', $date))
            ->when($filters['date_to'] ?? null, fn (Builder $q, string $date) => $q->whereEffectiveDate('<=', $date))
            ->when($filters['type'] ?? null, fn (Builder $q, string $type) => $q->whereIn('type', [$type, 'upcoming_'.$type]))
            ->when($exactType, fn (Builder $q, string $type) => $q->where('type', $type))
            ->when($filters['account_id'] ?? null, fn (Builder $q, $id) => $q->where('account_id', $id))
            ->when($filters['sub_category_id'] ?? null, fn (Builder $q, $id) => $q->where('sub_category_id', $id))
            ->when($filters['report_uncategorized'] ?? null, fn (Builder $q) => $q->whereNull('sub_category_id'))
            ->when($filters['report_currency'] ?? null, fn (Builder $q, string $currency) => $q->whereRaw('UPPER(TRIM(currency_snapshot)) = ?', [$currency]))
            ->with(['subCategory.category', 'account'])->orderByEffectiveDate()->orderBy('id');
        app(CategoryScopeService::class)->includingArchived()->applyToTransactions($query, $request->user(), FinanceContext::team($team));

        return $query->get();
    }

    private function categoryRows(Collection $transactions): Collection
    {
        return $transactions->groupBy(fn (Transaction $transaction): string => ($transaction->sub_category_id ?? 'none').'|'.$this->currency($transaction))
            ->map(function (Collection $items): array {
                $first = $items->first();
                return ['sub_category_id' => $first->sub_category_id, 'currency' => $this->currency($first),
                    'category' => $first->subCategory?->category?->name, 'sub_category' => $first->subCategory?->name,
                    ...$this->transactionTotals($items)];
            })->values();
    }

    public function exportCashflow(Request $request, FinanceScope $team): \Symfony\Component\HttpFoundation\Response
    {
        return $this->teamReadSnapshot($request, $team, 'reports.view', function (FinanceScope $current) use ($request) {
            abort_unless(app(ScopedPermissionReadLock::class)->allows($request->user(), $current, 'reports.export'), 403);
            $this->filters($request);
            return response()->streamDownload(function () use ($request, $current): void {
                $this->teamReadSnapshot($request, $current, 'reports.view', function (FinanceScope $locked) use ($request) {
                    abort_unless(app(ScopedPermissionReadLock::class)->allows($request->user(), $locked, 'reports.export'), 403);
                    abort_unless(app(CategoryScopeSnapshotLock::class)->matches((int) $locked->id), 409);
                    $items = $this->cashflow($request, $locked, $this->filters($request));
                    $section = $request->validate(['report_section' => ['nullable', Rule::in(['monthly', 'income-vs-expense'])]])['report_section'] ?? null;
                    if ($section !== null) {
                        $eligible = $items->filter(fn (Transaction $item): bool => $item->effectiveDate() !== null
                            && ($section !== 'income-vs-expense' || in_array($item->type, ['income', 'expense'], true)));
                        $out = fopen('php://output', 'wb');
                        fputcsv($out, [__('lang.month'), __('lang.income'), __('lang.expense'), __('lang.net_total'),
                            __('lang.upcoming_income'), __('lang.upcoming_expense'), __('lang.currency'), __('lang.transactions')], escape: '');
                        foreach ($eligible->groupBy(fn (Transaction $item): string => $item->effectiveDate()->format('Y-m').'|'.$this->currency($item))->sortKeys() as $group) {
                            $first = $group->first();
                            $currency = $this->currency($first);
                            $totals = $currency === 'UNKNOWN' ? null : $this->transactionTotals($group);
                            fputcsv($out, [$first->effectiveDate()->format('Y-m'), $totals['income_total'] ?? '', $totals['expense_total'] ?? '',
                                $totals['net_total'] ?? '', $totals['upcoming_income_total'] ?? '', $totals['upcoming_expense_total'] ?? '',
                                $currency, $totals['transaction_count'] ?? $group->count()], escape: '');
                        }
                        fclose($out);
                        return response('');
                    }
                    $rows = $this->categoryRows($items->filter(fn (Transaction $item): bool => $this->currency($item) !== 'UNKNOWN'));
                    $out = fopen('php://output', 'wb');
                    fputcsv($out, [__('lang.category'), __('lang.sub_category'), __('lang.income'), __('lang.expense'),
                        __('lang.upcoming_income'), __('lang.upcoming_expense'), __('lang.currency'), __('lang.transactions')], escape: '');
                    foreach ($rows as $row) {
                        fputcsv($out, [$this->csvText($row['category']), $this->csvText($row['sub_category']),
                            $row['income_total'], $row['expense_total'], $row['upcoming_income_total'], $row['upcoming_expense_total'],
                            $row['currency'], $row['transaction_count']], escape: '');
                    }
                    foreach ($items->filter(fn (Transaction $item): bool => $this->currency($item) === 'UNKNOWN')->groupBy('sub_category_id') as $group) {
                        $first = $group->first();
                        fputcsv($out, [$this->csvText($first->subCategory?->category?->name), $this->csvText($first->subCategory?->name),
                            '', '', '', '', 'UNKNOWN', $group->count()], escape: '');
                    }
                    fclose($out);
                    return response('');
                });
            }, 'team-cashflow.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        });
    }

    public function exportContributions(Request $request, FinanceScope $team): \Symfony\Component\HttpFoundation\Response
    {
        return $this->teamReadSnapshot($request, $team, 'reports.view', function (FinanceScope $current) use ($request) {
            $permissions = app(ScopedPermissionReadLock::class);
            abort_unless($permissions->allows($request->user(), $current, 'reports.export')
                && $permissions->allows($request->user(), $current, 'teams.contributions.view'), 403);
            $this->contributionFilters($request);
            return response()->streamDownload(function () use ($request, $current): void {
                $this->teamReadSnapshot($request, $current, 'reports.view', function (FinanceScope $locked) use ($request) {
                    $permissions = app(ScopedPermissionReadLock::class);
                    abort_unless($permissions->allows($request->user(), $locked, 'reports.export')
                        && $permissions->allows($request->user(), $locked, 'teams.contributions.view'), 403);
                    abort_unless(app(CategoryScopeSnapshotLock::class)->matches((int) $locked->id), 409);
                    $items = $this->contributions($request, $locked, $this->contributionFilters($request));
                    $groups = $items->filter(fn (TeamContribution $item): bool => $this->contributionCurrency($item) !== 'UNKNOWN')
                        ->groupBy(fn (TeamContribution $item): string => $this->contributionCurrency($item))->sortKeys();
                    $out = fopen('php://output', 'wb');
                    fputcsv($out, [__('lang.currency'), __('lang.total'), __('lang.team_contribution_status_pending'),
                        __('lang.team_contribution_status_confirmed'), __('lang.team_contribution_status_rejected'),
                        __('lang.team_contribution_mode_member_personal'), __('lang.team_contribution_mode_team_recorded'),
                        __('lang.team_contribution_count')], escape: '');
                    foreach ($groups as $currency => $group) {
                        $row = $this->contributionSummary($group);
                        fputcsv($out, [$currency, $row['total_amount'], $row['pending_amount'], $row['confirmed_amount'],
                            $row['rejected_amount'], $row['member_personal_amount'], $row['team_recorded_amount'], $row['total_count']], escape: '');
                    }
                    $unknown = $items->filter(fn (TeamContribution $item): bool => $this->contributionCurrency($item) === 'UNKNOWN')->count();
                    if ($unknown) fputcsv($out, ['UNKNOWN', '', '', '', '', '', '', $unknown], escape: '');
                    fclose($out);
                    return response('');
                });
            }, 'team-contributions.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        });
    }

    public function exportDebt(Request $request, FinanceScope $team): \Symfony\Component\HttpFoundation\Response
    {
        return $this->teamReadSnapshot($request, $team, 'reports.view', function (FinanceScope $current) use ($request) {
            $this->assertDebtExportAllowed($request, $current);
            return response()->streamDownload(function () use ($request, $current): void {
                $this->teamReadSnapshot($request, $current, 'reports.view', function (FinanceScope $locked) use ($request) {
                    $this->assertDebtExportAllowed($request, $locked);
                    abort_unless(app(CategoryScopeSnapshotLock::class)->matches((int) $locked->id), 409);
                    $report = app(\App\Services\Auth\PermissionScopeContext::class)->runForScope($locked,
                        fn () => app(TeamDebtReport::class)->forUser($locked, $request->user()));
                    abort_if($report['unavailable'], 409, __('lang.team_report_debt_currency_unavailable'));
                    $out = fopen('php://output', 'wb');
                    fputcsv($out, [__('lang.team_debt_as_of'), __('lang.currency'), __('lang.amount_due'),
                        __('lang.amount_paid'), __('lang.remaining')], escape: '');
                    if ($report['summary'] !== null) {
                        $row = $report['summary'];
                        fputcsv($out, [now('UTC')->toISOString(), $row['currency'], $row['due'], $row['paid'], $row['remaining']], escape: '');
                    }
                    fclose($out);
                    return response('');
                });
            }, 'team-debt.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        });
    }

    private function assertDebtExportAllowed(Request $request, FinanceScope $team): void
    {
        $permissions = app(ScopedPermissionReadLock::class);
        abort_unless($permissions->allows($request->user(), $team, 'reports.export')
            && $permissions->allows($request->user(), $team, 'teams.settlements.view'), 403);
    }

    private function csvText(?string $value): string
    {
        $value ??= '';
        return preg_match('/^[\s\x00-\x1f]*[=+@\-]/u', $value) ? "'".$value : $value;
    }

    private function transactionTotals(Collection $transactions): array
    {
        $income = BigDecimal::zero();
        $expense = BigDecimal::zero();
        $upcomingIncome = BigDecimal::zero();
        $upcomingExpense = BigDecimal::zero();
        $settledCount = 0;
        foreach ($transactions as $transaction) {
            if ($transaction->type === 'income') {
                $income = $income->plus($transaction->amount);
                $settledCount++;
            } elseif ($transaction->type === 'expense') {
                $expense = $expense->plus($transaction->amount);
                $settledCount++;
            } elseif ($transaction->type === 'upcoming_income') {
                $upcomingIncome = $upcomingIncome->plus($transaction->amount);
            } elseif ($transaction->type === 'upcoming_expense') {
                $upcomingExpense = $upcomingExpense->plus($transaction->amount);
            }
        }

        return [
            'income_total' => (string) $income->toScale(3),
            'expense_total' => (string) $expense->toScale(3),
            'net_total' => (string) $income->minus($expense)->toScale(3),
            'upcoming_income_total' => (string) $upcomingIncome->toScale(3),
            'upcoming_expense_total' => (string) $upcomingExpense->toScale(3),
            'transaction_count' => $settledCount,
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
