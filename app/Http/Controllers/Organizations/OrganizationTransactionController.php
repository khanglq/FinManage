<?php

namespace App\Http\Controllers\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Transactions\StoreTransactionRequest;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Modules\Cashbook\Application\RecordTransaction;
use App\Queries\TransactionReportQuery;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\TransactionCurrencyReader;
use App\Services\TransactionReceiptService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrganizationTransactionController extends Controller
{
    public function index(Request $request, FinanceScope $organization, CategoryScopeService $categories): Response
    {
        $permissions = app(PermissionProvider::class);
        $this->authorizeView($request, $organization);
        $filters = $this->filters($request);

        $context = FinanceContext::organization($organization);
        $summary = app(TransactionReportQuery::class)->handle($request->user(), $filters, historical: true, context: $context);
        $query = Transaction::query()->forFinanceScope($organization)->withTrashed()
            ->with(['account', 'subCategory.category', 'financeOperationLink'])->latest('transaction_date')->latest('id');
        $categories->includingArchived()->applyToTransactions($query, $request->user(), $context);
        $this->applyFilters($query, $filters);
        $items = $query->paginate(15)->withQueryString()->through(fn (Transaction $transaction): array => [
            'id' => $transaction->id,
            'name' => $transaction->name,
            'type' => $transaction->type,
            'status' => $transaction->status,
            'amount' => $transaction->amount,
            'currency' => app(TransactionCurrencyReader::class)->resolve($transaction) ?? 'UNKNOWN',
            'date' => $transaction->transaction_date?->toDateString(),
            'due_date' => $transaction->due_date?->toDateString(),
            'account_id' => $transaction->account_id,
            'sub_category_id' => $transaction->sub_category_id,
            'reference' => $transaction->reference,
            'description' => $transaction->description,
            'account' => $transaction->account?->name,
            'category' => $transaction->subCategory?->name,
            'has_receipt' => $transaction->receipt_path !== null,
            'is_voided' => $transaction->trashed(),
            'is_operation' => $transaction->financeOperationLink !== null,
        ]);
        $availableCategories = $categories->allowedSubCategories($request->user(), $context);
        $leafIds = SubCategory::query()->whereIn('id', $availableCategories->pluck('id'))
            ->whereDoesntHave('children')->pluck('id');

        return Inertia::render('Organizations/Transactions', [
            'organization' => ['id' => $organization->id, 'name' => $organization->name, 'code' => $organization->code],
            'items' => $items,
            'summary' => $summary['summary'],
            'summary_by_currency' => $summary['summary_by_currency'],
            'unknown_currency_count' => $summary['unknown_currency_count'],
            'filters' => $filters,
            'accounts' => Account::query()->forFinanceScope($organization)->where('is_active', true)
                ->orderBy('name')->get(['id', 'name', 'currency']),
            'filter_accounts' => Account::withTrashed()->forFinanceScope($organization)->orderBy('name')->get(['id', 'name']),
            'sub_categories' => $availableCategories->whereIn('id', $leafIds)->values(),
            'filter_sub_categories' => $categories->includingArchived()->allowedSubCategories($request->user(), $context),
            'can_setup' => app(OrganizationFinanceSetupController::class)->canSetup($request, $organization),
            'can_create' => $organization->status === 'active' && $permissions->canInScope($request->user(), $organization, 'transactions.create'),
            'can_update' => $organization->status === 'active' && $permissions->canInScope($request->user(), $organization, 'transactions.update'),
            'can_delete' => $organization->status === 'active' && $permissions->canInScope($request->user(), $organization, 'transactions.delete'),
            'can_pay' => $organization->status === 'active' && $permissions->canInScope($request->user(), $organization, 'transactions.pay'),
            'can_import' => $organization->status === 'active' && $permissions->canInScope($request->user(), $organization, 'transactions.import')
                && $permissions->canInScope($request->user(), $organization, 'transactions.create'),
            'can_export' => $permissions->canInScope($request->user(), $organization, 'transactions.export'),
        ]);
    }

    public function export(Request $request, FinanceScope $organization, CategoryScopeService $categories): StreamedResponse
    {
        $this->authorizeView($request, $organization);
        abort_unless(app(PermissionProvider::class)->canInScope($request->user(), $organization, 'transactions.export'), 403);
        $filters = $this->filters($request);
        $includeVoided = $request->boolean('include_voided');
        $query = Transaction::query()->forFinanceScope($organization)->whereNull('project_id')
            ->when($includeVoided, fn ($query) => $query->withTrashed())->orderBy('id');
        $categories->includingArchived()->applyToTransactions($query, $request->user(), FinanceContext::organization($organization));
        $this->applyFilters($query, $filters);
        return response()->streamDownload(function () use ($query, $includeVoided): void {
            $output = fopen('php://output', 'wb');
            if ($output === false) return;
            $columns = ['account_id', 'sub_category_id', 'type', 'name', 'amount', 'transaction_date', 'due_date', 'reference', 'description'];
            if ($includeVoided) array_push($columns, 'id', 'currency', 'status', 'is_voided');
            fputcsv($output, $columns);
            $query->chunkById(500, function ($transactions) use ($output, $includeVoided): void {
                foreach ($transactions as $transaction) {
                    $row = [$transaction->account_id, $transaction->sub_category_id, $transaction->type, $transaction->name,
                        $transaction->amount, $transaction->transaction_date?->toDateString(), $transaction->due_date?->toDateString(),
                        $transaction->reference, $transaction->description];
                    if ($includeVoided) array_push($row, $transaction->id, app(TransactionCurrencyReader::class)->historical($transaction),
                        $transaction->status, $transaction->trashed() ? '1' : '0');
                    fputcsv($output, $row);
                }
            });
            fclose($output);
        }, 'finmanage-transactions.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function filters(Request $request): array
    {
        return $request->validate(['search' => ['nullable', 'string', 'max:255'], 'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('date_from') ? ['after_or_equal:date_from'] : [])],
            'type' => ['nullable', Rule::in(['income', 'expense', 'upcoming_income', 'upcoming_expense'])],
            'account_id' => ['nullable', 'integer', 'min:1'], 'sub_category_id' => ['nullable', 'integer', 'min:1']]);
    }

    private function applyFilters(Builder $query, array $filters): void
    {
        foreach (['type', 'account_id', 'sub_category_id'] as $field) if (! empty($filters[$field])) $query->where($field, $filters[$field]);
        if (! empty($filters['date_from'])) $query->whereDate('transaction_date', '>=', $filters['date_from']);
        if (! empty($filters['date_to'])) $query->whereDate('transaction_date', '<=', $filters['date_to']);
        if (! empty($filters['search'])) {
            $search = '%'.trim($filters['search']).'%';
            $query->where(fn ($query) => $query->where('name', 'like', $search)
                ->orWhere('reference', 'like', $search)->orWhere('description', 'like', $search));
        }
    }

    public function receipt(Request $request, FinanceScope $organization, Transaction $transaction, CategoryScopeService $categories): BinaryFileResponse
    {
        $this->authorizeView($request, $organization);
        abort_unless((int) $transaction->finance_scope_id === (int) $organization->id && $transaction->project_id === null, 404);
        $query = Transaction::query()->withTrashed()->whereKey($transaction->id);
        $categories->includingArchived()->applyToTransactions($query, $request->user(), FinanceContext::organization($organization));
        abort_unless($query->exists() && $transaction->receipt_path, 404);
        $path = app(TransactionReceiptService::class)->resolvePath($transaction->receipt_path, $transaction);
        abort_unless($path, 404);

        return response()->file($path, [
            'Content-Type' => $transaction->receipt_mime ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="'.str_replace('"', '', $transaction->receipt_original_name ?: 'receipt').'"',
        ]);
    }

    private function authorizeView(Request $request, FinanceScope $organization): void
    {
        $permissions = app(PermissionProvider::class);
        $member = FinanceScopeMember::query()->where('finance_scope_id', $organization->id)
            ->where('user_id', $request->user()->id)->where('status', 'active')->exists();
        abort_unless(in_array($organization->status, ['active', 'archived'], true)
            && $member && $permissions->canInScope($request->user(), $organization, 'transactions.view'), 403);
    }

    public function store(Request $request, FinanceScope $organization, RecordTransaction $record): RedirectResponse
    {
        $record->authorize($request->user(), $organization);

        $data = $request->validate([
            ...StoreTransactionRequest::transactionRules(),
            'sub_category_id' => ['required', 'integer', 'exists:sub_categories,id'],
            'finance_scope_id' => ['sometimes', 'integer', Rule::in([$organization->id])],
            'organization_id' => ['sometimes', 'integer', Rule::in([$organization->id])],
            'project_id' => ['prohibited'],
            'global_sub_category_id' => ['prohibited'],
            'project_sub_category_id' => ['prohibited'],
        ]);

        $record->handle($request->user(), $organization, $data);

        return back()->with('success', __('lang.transaction_created'));
    }

    public function update(Request $request, FinanceScope $organization, Transaction $transaction, RecordTransaction $record): RedirectResponse
    {
        $record->authorize($request->user(), $organization, 'transactions.update');
        $data = $request->validate([
            ...StoreTransactionRequest::transactionRules(),
            'sub_category_id' => ['required', 'integer', 'exists:sub_categories,id'],
            'finance_scope_id' => ['sometimes', 'integer', Rule::in([$organization->id])],
            'organization_id' => ['sometimes', 'integer', Rule::in([$organization->id])],
            'project_id' => ['prohibited'],
            'global_sub_category_id' => ['prohibited'],
            'project_sub_category_id' => ['prohibited'],
        ]);
        $record->handle($request->user(), $organization, $data, $transaction);

        return back()->with('success', __('lang.transaction_updated'));
    }

    public function destroy(Request $request, FinanceScope $organization, Transaction $transaction, RecordTransaction $record): RedirectResponse
    {
        $record->voidTransaction($request->user(), $organization, $transaction);

        return back()->with('success', __('lang.transaction_deleted'));
    }

    public function destroyReceipt(Request $request, FinanceScope $organization, Transaction $transaction, RecordTransaction $record): RedirectResponse
    {
        $record->detachReceipt($request->user(), $organization, $transaction);

        return back()->with('success', __('lang.receipt_deleted'));
    }

    public function pay(Request $request, FinanceScope $organization, Transaction $transaction, RecordTransaction $record): RedirectResponse
    {
        $record->authorize($request->user(), $organization, 'transactions.pay');
        $data = $request->validate(['account_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'payment_date' => ['sometimes', 'required', 'date_format:Y-m-d', 'before_or_equal:today']]);
        $record->pay($request->user(), $organization, $transaction, $data['account_id'] ?? null, $data['payment_date'] ?? null);

        return back()->with('success', __('lang.transaction_paid'));
    }
}
