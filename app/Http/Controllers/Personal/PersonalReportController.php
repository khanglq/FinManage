<?php

namespace App\Http\Controllers\Personal;

use App\Enums\TransactionType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Personal\Concerns\ResolvesPersonalFinanceScope;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Services\Finance\TransactionCurrencyReader;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PersonalReportController extends Controller
{
    use ResolvesPersonalFinanceScope;

    public function index(Request $request): Response
    {
        return $this->personalReadSnapshot($request, fn (FinanceScope $scope): Response => $this->report($request, $scope));
    }

    public function hub(Request $request): Response
    {
        return $this->personalReadSnapshot($request, fn (FinanceScope $scope): Response => Inertia::render('Personal/ReportHub'));
    }

    public function accounts(Request $request): Response
    {
        return $this->personalReadSnapshot($request, function (FinanceScope $scope) use ($request): Response {
            $filters = $this->filters($request, $scope);
            return Inertia::render('Personal/AccountReport', [
                'filters' => $filters, 'rows' => $this->accountRows($scope, $filters),
                'report_path' => '/personal/finance/reports/accounts', 'hub_path' => '/personal/finance/reports/hub',
            ]);
        });
    }

    public function accountExport(Request $request): StreamedResponse
    {
        $rows = $this->personalReadSnapshot($request, fn (FinanceScope $scope) => $this->accountRows($scope, $this->filters($request, $scope))->all());
        return response()->streamDownload(function () use ($request, $rows): void {
            $this->personalExportStream($request, function () use ($rows): void {
                $out = fopen('php://output', 'wb');
                fputcsv($out, [__('lang.account'), __('lang.currency'), __('lang.income'), __('lang.expense'), __('lang.net_total'), __('lang.upcoming_income'), __('lang.upcoming_expense'), __('lang.transactions')], escape: '');
                foreach ($rows as $row) {
                    fputcsv($out, [$this->csvText($row['name']), $row['currency'], $row['income_total'] ?? '', $row['expense_total'] ?? '',
                        $row['net_total'] ?? '', $row['upcoming_income_total'] ?? '', $row['upcoming_expense_total'] ?? '', $row['transaction_count']], escape: '');
                }
                fclose($out);
            });
        }, 'personal-account-report.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function accountRows(FinanceScope $scope, array $filters): Collection
    {
        $items = $this->transactions($scope, $filters)->groupBy('account_id');
        return Account::withTrashed()->forFinanceScope($scope)
            ->when($filters['account_id'] ?? null, fn ($query, $id) => $query->whereKey($id))
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'currency', 'deleted_at'])
            ->flatMap(function (Account $account) use ($items): Collection {
                $groups = ($items->get($account->id) ?? collect())->groupBy(fn (Transaction $item): string => $this->currency($item));
                if ($groups->isEmpty()) $groups->put(strtoupper(trim((string) $account->currency)) ?: 'UNKNOWN', collect());
                return $groups->sortKeys()->map(function (Collection $group, string $currency) use ($account): array {
                    return ['id' => $account->id, 'name' => $account->name, 'archived' => $account->trashed(), 'currency' => $currency,
                        ...($currency === 'UNKNOWN' ? ['income_total' => null, 'expense_total' => null, 'net_total' => null,
                            'upcoming_income_total' => null, 'upcoming_expense_total' => null] : $this->totals($group)),
                        'transaction_count' => $group->count()];
                })->values();
            })->values();
    }

    public function analysis(Request $request, string $view): Response
    {
        abort_unless(in_array($view, ['monthly', 'income-vs-expense', 'categories'], true), 404);
        return $this->personalReadSnapshot($request, fn (FinanceScope $scope): Response => $this->report($request, $scope, $view));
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

    public function transactionReport(Request $request, string $kind): Response
    {
        $type = $this->reportType($kind);
        return $this->personalReadSnapshot($request, function (FinanceScope $scope) use ($request, $kind, $type): Response {
            $filters = $this->filters($request, $scope);
            unset($filters['type']);
            $items = $this->transactions($scope, $filters, $type);
            $known = $items->filter(fn (Transaction $item): bool => $this->currency($item) !== 'UNKNOWN');
            return Inertia::render('Personal/TransactionReport', [
                'report_key' => $kind,
                'filters' => $filters,
                'items' => $items->map(fn (Transaction $item): array => [
                    'id' => $item->id, 'name' => $item->name, 'type' => $item->type,
                    'status' => $item->status, 'date' => $item->effectiveDate()?->toDateString(),
                    'account' => $item->account?->name, 'category' => $item->subCategory?->category?->name,
                    'sub_category' => $item->subCategory?->name, 'amount' => (string) $item->amount,
                    'currency' => $this->currency($item),
                ])->values(),
                'summary_by_currency' => $known->groupBy(fn (Transaction $item): string => $this->currency($item))
                    ->sortKeys()->map(fn (Collection $rows): array => $this->totals($rows))->all(),
                'unknown_currency_count' => $items->count() - $known->count(),
                'accounts' => Account::query()->forFinanceScope($scope)->orderBy('name')->get(['id', 'name']),
                'sub_categories' => SubCategory::query()->forFinanceScope($scope)->with('category:id,name')->orderBy('name')->get(['id', 'name', 'category_id']),
            ]);
        });
    }

    public function transactionExport(Request $request, string $kind): StreamedResponse
    {
        return $this->exportForType($request, $this->reportType($kind), true);
    }

    private function report(Request $request, FinanceScope $scope, string $view = 'overview'): Response
    {
        $filters = $this->filters($request, $scope);
        $transactions = $this->transactions($scope, $filters);

        $known = $transactions->filter(fn (Transaction $transaction): bool => $this->currency($transaction) !== 'UNKNOWN');
        $unknownCount = $transactions->count() - $known->count();
        $groups = $known->groupBy(fn (Transaction $transaction): string => $this->currency($transaction));
        if ($transactions->isEmpty() && $scope->currency_code) {
            $groups->put($scope->currency_code, collect());
        }
        $summaries = $groups->sortKeys()->map(fn (Collection $items): array => $this->totals($items))->all();
        $rows = $known
            ->groupBy(fn (Transaction $transaction): string => ($transaction->sub_category_id ?? 'none').'|'.$this->currency($transaction))
            ->map(function ($items): array {
                $first = $items->first();

                return [
                    'sub_category_id' => $first?->sub_category_id,
                    'currency' => $this->currency($first),
                    'category' => $first?->subCategory?->category?->name,
                    'sub_category' => $first?->subCategory?->name,
                    ...$this->totals($items),
                    'transaction_count' => $items->count(),
                ];
            })
            ->values();
        $monthlyRows = $known->filter(fn (Transaction $transaction): bool => $transaction->effectiveDate() !== null)
            ->groupBy(fn (Transaction $transaction): string => $transaction->effectiveDate()->format('Y-m').'|'.$this->currency($transaction))
            ->sortKeys()
            ->map(fn (Collection $items): array => [
                'month' => $items->first()->effectiveDate()->format('Y-m'),
                'currency' => $this->currency($items->first()),
                ...$this->totals($items),
            ])->values();

        return Inertia::render('Personal/Reports', [
            'report_view' => $view,
            'scope' => ['id' => $scope->id, 'type' => $scope->type->value],
            'rows' => $rows,
            'monthly_rows' => $monthlyRows,
            'filters' => $filters,
            'accounts' => Account::query()->forFinanceScope($scope)->orderBy('name')->get(['id', 'name']),
            'sub_categories' => SubCategory::query()->forFinanceScope($scope)->with('category:id,name')
                ->orderBy('name')->get(['id', 'name', 'category_id']),
            'summary' => $unknownCount === 0 && count($summaries) === 1 ? reset($summaries) : null,
            'summary_by_currency' => $summaries,
            'unknown_currency_count' => $unknownCount,
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        return $this->exportForType($request, null, false);
    }

    private function exportForType(Request $request, ?string $type, bool $exact): StreamedResponse
    {
        // Materialize the authorized dataset under the same snapshot as the report;
        // the download callback must never issue an unguarded query after it ends.
        $rows = $this->personalReadSnapshot($request, function (FinanceScope $scope) use ($request, $type, $exact): array {
            $filters = $this->filters($request, $scope);
            if ($exact) unset($filters['type']);
            $transactions = $this->transactions($scope, $filters, $type);
            if (! $exact && $request->query('only_actual') === '1') {
                $transactions = $transactions->filter(fn (Transaction $item): bool => in_array($item->type, [TransactionType::Income->value, TransactionType::Expense->value], true));
            }

            return $transactions->map(fn (Transaction $item): array => [
                $item->id,
                $item->effectiveDate()?->toDateString(),
                $this->csvText($item->name),
                __('lang.'.$item->type),
                match ($item->status) {
                    'settled' => __('lang.status_settled'),
                    'pending' => __('lang.status_pending'),
                    'upcoming' => __('lang.upcoming'),
                },
                $this->csvText($item->account?->name),
                $this->csvText($item->subCategory?->category?->name),
                $this->csvText($item->subCategory?->name),
                $item->amount,
                $this->currency($item),
            ])->all();
        });

        return response()->streamDownload(function () use ($request, $rows): void {
            $this->personalExportStream($request, function () use ($rows): void {
                $output = fopen('php://output', 'wb');
                fputcsv($output, ['ID', __('lang.date'), __('lang.name'), __('lang.type'), __('lang.status'), __('lang.account'),
                    __('lang.category'), __('lang.sub_category'), __('lang.amount'), __('lang.currency')], escape: '');
                foreach ($rows as $row) {
                    fputcsv($output, $row, escape: '');
                }
                fclose($output);
            });
        }, 'personal-report.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function csvText(?string $value): string
    {
        $value ??= '';

        return preg_match('/^[\s\x00-\x1f]*[=+@\-]/u', $value) ? "'".$value : $value;
    }

    private function filters(Request $request, FinanceScope $scope): array
    {
        return $request->validate([
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'type' => ['nullable', Rule::in(['income', 'expense'])],
            'account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('finance_scope_id', $scope->id)],
            'sub_category_id' => ['nullable', 'integer', Rule::exists('sub_categories', 'id')->where('finance_scope_id', $scope->id)],
        ], [], [
            'date_from' => __('lang.date_from'), 'date_to' => __('lang.date_to'),
            'type' => __('lang.type'), 'account_id' => __('lang.account'),
            'sub_category_id' => __('lang.sub_category'),
        ]);
    }

    private function transactions(FinanceScope $scope, array $filters, ?string $exactType = null): Collection
    {
        return Transaction::query()->forFinanceScope($scope)
            ->where(function ($query): void {
                $query->where(fn ($actual) => $actual->where('status', 'settled')
                    ->whereIn('type', [TransactionType::Income->value, TransactionType::Expense->value]))
                    ->orWhere(fn ($planned) => $planned->whereIn('status', ['pending', 'upcoming'])
                        ->whereIn('type', [TransactionType::UpcomingIncome->value, TransactionType::UpcomingExpense->value]));
            })
            ->when($filters['date_from'] ?? null, fn ($query, $date) => $query->whereEffectiveDate('>=', $date))
            ->when($filters['date_to'] ?? null, fn ($query, $date) => $query->whereEffectiveDate('<=', $date))
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->whereIn('type', [$type, 'upcoming_'.$type]))
            ->when($exactType, fn ($query, $type) => $query->where('type', $type))
            ->when($filters['account_id'] ?? null, fn ($query, $id) => $query->where('account_id', $id))
            ->when($filters['sub_category_id'] ?? null, fn ($query, $id) => $query->where('sub_category_id', $id))
            ->with(['subCategory.category', 'account'])->orderByEffectiveDate()->orderBy('id')->get();
    }

    private function currency(Transaction $transaction): string
    {
        return app(TransactionCurrencyReader::class)->historical($transaction);
    }

    private function totals(Collection $transactions): array
    {
        $income = BigDecimal::zero();
        $expense = BigDecimal::zero();
        $upcomingIncome = BigDecimal::zero();
        $upcomingExpense = BigDecimal::zero();
        foreach ($transactions as $transaction) {
            if ($transaction->type === TransactionType::Income->value) {
                $income = $income->plus($transaction->amount);
            } elseif ($transaction->type === TransactionType::Expense->value) {
                $expense = $expense->plus($transaction->amount);
            } elseif ($transaction->type === TransactionType::UpcomingIncome->value) {
                $upcomingIncome = $upcomingIncome->plus($transaction->amount);
            } elseif ($transaction->type === TransactionType::UpcomingExpense->value) {
                $upcomingExpense = $upcomingExpense->plus($transaction->amount);
            }
        }

        return [
            'income_total' => (string) $income->toScale(3),
            'expense_total' => (string) $expense->toScale(3),
            'net_total' => (string) $income->minus($expense)->toScale(3),
            'upcoming_income_total' => (string) $upcomingIncome->toScale(3),
            'upcoming_expense_total' => (string) $upcomingExpense->toScale(3),
        ];
    }
}
