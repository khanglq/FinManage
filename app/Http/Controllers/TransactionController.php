<?php

namespace App\Http\Controllers;

use App\Http\Requests\Transactions\StoreTransactionRequest;
use App\Models\Account;
use App\Models\Transaction;
use App\Modules\Cashbook\Application\RecordTransaction;
use App\Queries\TransactionReportQuery;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\TransactionCurrencyReader;
use App\Services\Import\ImportBatchFeature;
use App\Services\Scopes\DefaultOrganizationScopeService;
use App\Services\TransactionReceiptService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TransactionController extends Controller
{
    public function __construct(private readonly CategoryScopeService $categoryScopeService) {}

    public function index(Request $request, TransactionReportQuery $query): Response
    {
        return $this->renderIndex($request, $query, []);
    }

    public function income(Request $request, TransactionReportQuery $query): Response
    {
        return $this->renderIndex($request, $query, ['type' => 'income'], __('lang.income'));
    }

    public function expense(Request $request, TransactionReportQuery $query): Response
    {
        return $this->renderIndex($request, $query, ['type' => 'expense'], __('lang.expense'));
    }

    public function upcomingIncome(Request $request, TransactionReportQuery $query): Response
    {
        return $this->renderIndex($request, $query, ['type' => 'upcoming_income'], __('lang.upcoming_income'));
    }

    public function upcomingExpense(Request $request, TransactionReportQuery $query): Response
    {
        return $this->renderIndex($request, $query, ['type' => 'upcoming_expense'], __('lang.upcoming_expense'));
    }

    public function store(StoreTransactionRequest $request, RecordTransaction $record): RedirectResponse
    {
        $record->handle($request->user(), app(DefaultOrganizationScopeService::class)->getOrCreate(), $request->validated());

        return back()->with('success', __('lang.transaction_created'));
    }

    public function update(
        StoreTransactionRequest $request,
        Transaction $transaction,
        RecordTransaction $record,
    ): RedirectResponse {
        $record->handle($request->user(), app(DefaultOrganizationScopeService::class)->getOrCreate(), $request->validated(), $transaction);

        return back()->with('success', __('lang.transaction_updated'));
    }

    public function destroy(
        Request $request,
        Transaction $transaction,
        RecordTransaction $record,
    ): RedirectResponse {
        $record->voidTransaction($request->user(), app(DefaultOrganizationScopeService::class)->getOrCreate(), $transaction);

        return back()->with('success', __('lang.transaction_deleted'));
    }

    public function pay(Request $request, Transaction $transaction, RecordTransaction $record): RedirectResponse
    {
        $data = $request->validate(['account_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'payment_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'date_resolutions' => ['sometimes', 'array:payment_date'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399']]);
        $record->pay($request->user(), app(DefaultOrganizationScopeService::class)->getOrCreate(), $transaction, $data['account_id'] ?? null, $data['payment_date'] ?? null, null, false, $data['date_resolutions'] ?? []);

        return back()->with('success', __('lang.transaction_paid'));
    }

    public function export(Request $request, CategoryScopeService $categoryScopeService): StreamedResponse
    {
        app(RecordTransaction::class)->authorize($request->user(), app(DefaultOrganizationScopeService::class)->getOrCreate(), 'transactions.export');
        $includeVoided = $request->boolean('include_voided');
        $query = Transaction::query()->when($includeVoided, fn ($query) => $query->withTrashed())->orderBy('id');
        ($includeVoided ? $categoryScopeService->includingArchived() : $categoryScopeService)->applyToTransactions($query, $request->user());

        foreach (['type', 'account_id', 'sub_category_id'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->input($filter));
            }
        }

        if ($request->filled('search')) {
            $search = '%'.trim((string) $request->string('search')).'%';
            $query->where(function ($query) use ($search): void {
                $query->where('name', 'like', $search)
                    ->orWhere('reference', 'like', $search)
                    ->orWhere('description', 'like', $search);
            });
        }

        if ($request->filled('date_from')) {
            $query->whereEffectiveDate('>=', (string) $request->string('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereEffectiveDate('<=', (string) $request->string('date_to'));
        }

        return response()->streamDownload(function () use ($query, $includeVoided): void {
            $output = fopen('php://output', 'wb');

            if ($output === false) {
                return;
            }

            $columns = [
                'account_id',
                'sub_category_id',
                'type',
                'name',
                'amount',
                'transaction_date',
                'due_date',
                'reference',
                'description',
            ];
            if ($includeVoided) {
                array_push($columns, 'id', 'currency', 'status', 'is_voided');
            }
            fputcsv($output, $columns);

            $query->chunkById(500, function ($transactions) use ($output, $includeVoided): void {
                foreach ($transactions as $transaction) {
                    $row = [
                        $transaction->account_id,
                        $transaction->sub_category_id,
                        $transaction->type,
                        $transaction->name,
                        $transaction->amount,
                        $transaction->transaction_date?->toDateString(),
                        $transaction->due_date?->toDateString(),
                        $transaction->reference,
                        $transaction->description,
                    ];
                    if ($includeVoided) {
                        array_push($row, $transaction->id,
                            app(TransactionCurrencyReader::class)->historical($transaction),
                            $transaction->status, $transaction->trashed() ? '1' : '0');
                    }
                    fputcsv($output, $row);
                }
            });

            fclose($output);
        }, 'finmanage-transactions.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function receipt(
        Request $request,
        Transaction $transaction,
        CategoryScopeService $categoryScopeService,
    ): BinaryFileResponse {
        $organization = app(DefaultOrganizationScopeService::class)->getOrCreate();
        app(RecordTransaction::class)->authorize($request->user(), $organization, 'transactions.view');
        abort_unless($transaction->project_id === null && (int) $transaction->finance_scope_id === (int) $organization->id, 404);
        $categoryScopeService->authorizeTransaction($request->user(), $transaction);
        abort_unless($transaction->receipt_path, 404);

        $path = app(TransactionReceiptService::class)->resolvePath($transaction->receipt_path, $transaction);
        abort_unless($path !== null, 404);

        return response()->file($path, [
            'Content-Type' => $transaction->receipt_mime ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="'.$transaction->receipt_original_name.'"',
        ]);
    }

    public function destroyReceipt(
        Request $request,
        Transaction $transaction,
        RecordTransaction $record,
    ): RedirectResponse {
        $record->detachReceipt($request->user(), app(DefaultOrganizationScopeService::class)->getOrCreate(), $transaction);

        return back()->with('success', __('lang.receipt_deleted'));
    }

    public function importTemplate(): StreamedResponse
    {
        return response()->streamDownload(function (): void {
            $output = fopen('php://output', 'wb');

            if ($output === false) {
                return;
            }

            fputcsv($output, [
                'account_id',
                'sub_category_id',
                'type',
                'name',
                'amount',
                'transaction_date',
                'due_date',
                'reference',
                'description',
            ]);
            fputcsv($output, [
                '1',
                '1',
                'expense',
                'Sample expense',
                '100000.000',
                now()->toDateString(),
                '',
                'SAMPLE-001',
                'Template row',
            ]);
            fclose($output);
        }, 'finmanage-transactions-template.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @param  array<string, mixed>  $forcedFilters
     */
    private function renderIndex(Request $request, TransactionReportQuery $query, array $forcedFilters, ?string $title = null): Response
    {
        app(RecordTransaction::class)->authorize($request->user(), app(DefaultOrganizationScopeService::class)->getOrCreate(), 'transactions.view');
        $filters = [
            ...$request->only(['date_from', 'date_to', 'type', 'account_id', 'sub_category_id', 'search']),
            ...$forcedFilters,
        ];

        return Inertia::render('Transactions/Index', [
            ...$query->handle($request->user(), $filters),
            'filters' => $filters,
            'title' => $title ?? __('lang.transactions'),
            'batch_import_enabled' => app(ImportBatchFeature::class)->enabled(null),
            'accounts' => Account::query()->global()->orderBy('name')->get(['id', 'name', 'currency', 'is_active']),
            'sub_categories' => $this->categoryScopeService->allowedSubCategories($request->user()),
            'typeOptions' => isset($forcedFilters['type'])
                ? [$forcedFilters['type']]
                : ['income', 'expense', 'upcoming_income', 'upcoming_expense'],
        ]);
    }
}
