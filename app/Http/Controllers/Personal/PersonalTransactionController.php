<?php

namespace App\Http\Controllers\Personal;

use App\Actions\Transactions\SettleScheduledTransaction;
use App\Enums\FinanceOperationTransactionRole;
use App\Enums\TransactionType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Personal\Concerns\ResolvesPersonalFinanceScope;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Rules\ReceiptValidationRules;
use App\Services\Finance\MoneyAmountPrecision;
use App\Services\Finance\OperationLegGuard;
use App\Services\Finance\TransactionCurrencyReader;
use App\Services\Finance\TransactionStateGuard;
use App\Services\TransactionReceiptService;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PersonalTransactionController extends Controller
{
    use ResolvesPersonalFinanceScope;

    public function __construct(
        private readonly TransactionReceiptService $receiptService,
        private readonly TransactionCurrencyReader $currencyReader,
    ) {}

    public function index(Request $request): Response
    {
        return $this->personalReadSnapshot($request, fn (FinanceScope $scope): Response => $this->listing($request, $scope));
    }

    public function dateResolution(Request $request): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i:s'], 'scope_settings_version' => ['required', 'integer', 'min:0']]);
        return $this->personalWriteFence($request, function () use ($data, $request) {
            $scope = FinanceScope::query()->findOrFail($this->personalScope($request)->id);
            try {
                $zone = (string) $scope->business_timezone;
                $midnights = \App\Services\Scopes\LocalDateAnchor::candidates($data['date'], $zone, '00:00:00');
                if (count($midnights) > 1 && $data['time'] !== '00:00:00') {
                    throw \Illuminate\Validation\ValidationException::withMessages(['time' => __('lang.scope_date_choice_repeated_time')]);
                }
                return response()->json(['timezone' => $zone,
                    'date_exists' => \App\Services\Scopes\LocalDateAnchor::dateHasInstants($data['date'], $zone),
                    'midnight_candidates' => $midnights,
                    'candidates' => \App\Services\Scopes\LocalDateAnchor::candidates($data['date'], $zone, $data['time'])]);
            } catch (\InvalidArgumentException) {
                throw \Illuminate\Validation\ValidationException::withMessages(['date' => __('lang.business_timezone_unknown')]);
            }
        }, checkSettingsVersion: true);
    }

    private function listing(Request $request, FinanceScope $scope): Response
    {
        $filters = $request->only(['date_from', 'date_to', 'type', 'account_id', 'sub_category_id', 'search']);
        if ($request->query('report_view') === '1') {
            $filters = array_merge($filters, $request->validate([
                'report_view' => ['required', Rule::in(['1'])],
                'report_currency' => ['required', 'regex:/^[A-Z]{3}$/'],
                'report_direction' => ['nullable', Rule::in(['income', 'expense'])],
                'report_uncategorized' => ['nullable', Rule::in(['1'])],
                'date_from' => ['nullable', 'date_format:Y-m-d'],
                'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            ]));
        }
        $query = Transaction::query()
            ->forFinanceScope($scope)
            ->withTrashed()
            ->with(['account', 'subCategory.category'])
            ->orderByEffectiveDate('desc')->latest('id');

        $this->applyFilters($query, $filters);

        $items = $query->paginate(15)->withQueryString();
        $items->getCollection()->each(function (Transaction $transaction): void {
            $transaction->setAttribute('resolved_currency', $this->currencyReader->resolve($transaction));
            $transaction->setAttribute('is_voided', $transaction->trashed());
        });

        $summaryResult = $this->summary($scope->id, $filters);
        $summaries = $summaryResult['totals'];

        return Inertia::render('Personal/Transactions/Index', [
            'scope' => ['id' => $scope->id, 'type' => $scope->type->value],
            'items' => $items,
            'summary' => count($summaries) === 1 && $summaryResult['unknown'] === 0 ? reset($summaries) : null,
            'summary_by_currency' => $summaries,
            'unknown_currency_count' => $summaryResult['unknown'],
            'filters' => $filters,
            'accounts' => Account::query()->forFinanceScope($scope)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'currency', 'is_active']),
            'sub_categories' => $this->subCategoryOptions($scope->id),
            'typeOptions' => ['income', 'expense', 'upcoming_income', 'upcoming_expense'],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $scope = $this->personalScope($request);
        $data = $this->validatedData($request, $scope->id);
        $type = TransactionType::from($data['type']);
        if ($type->isUpcoming()) $data['transaction_date'] = null;

        $this->personalWriteFence($request, function () use ($data, $request, $scope, $type): void {
            $transaction = Transaction::recordForCurrency($data['expected_account_currency'], [
                ...Arr::only($data, [
                    'account_id',
                    'sub_category_id',
                    'type',
                    'name',
                    'amount',
                    'transaction_date',
                    'due_date',
                    'reference',
                    'description',
                ]),
                'created_by_user_id' => $request->user()->id,
                'finance_scope_id' => $scope->id,
                'project_id' => null,
                'status' => $type->isUpcoming() ? 'upcoming' : 'settled',
            ], $data['date_resolutions'] ?? []);

            $this->receiptService->store($transaction, $data['receipt'] ?? null);
        }, checkSettingsVersion: true);

        return back()->with('success', __('lang.transaction_created'));
    }

    public function update(Request $request, Transaction $transaction): RedirectResponse
    {
        $scope = $this->personalScope($request);
        $transaction = $this->personalTransaction($request, $transaction);
        $this->personalWriteFence($request, function () use ($transaction, $request, $scope): void {
            $transaction = $this->lockPersonalTransaction((int) $scope->id, (int) $transaction->id);
            $data = $this->validatedData($request, (int) $scope->id, $transaction);
            $this->assertOperationTransactionUpdateAllowed($transaction, $data);
            $type = TransactionType::from($data['type']);
            app(TransactionStateGuard::class)->assertOrdinaryEdit($transaction, $type);
            if ($type->isUpcoming()) $data['transaction_date'] = null;
            $transaction->chooseDateResolutions($data['date_resolutions'] ?? [])->update([
                ...Arr::only($data, [
                    'account_id',
                    'sub_category_id',
                    'type',
                    'name',
                    'amount',
                    'transaction_date',
                    'due_date',
                    'reference',
                    'description',
                ]),
                'project_id' => null,
                'status' => $type->isUpcoming() ? 'upcoming' : 'settled',
            ]);

            $this->receiptService->store($transaction->refresh(), $data['receipt'] ?? null);
        }, checkSettingsVersion: true);

        return back()->with('success', __('lang.transaction_updated'));
    }

    public function destroy(Request $request, Transaction $transaction): RedirectResponse
    {
        $scope = $this->personalScope($request);
        $transaction = $this->personalTransaction($request, $transaction);
        $this->personalWriteFence($request, function () use ($transaction, $scope): void {
            $transaction = $this->lockPersonalTransaction((int) $scope->id, (int) $transaction->id);
            app(OperationLegGuard::class)->assertOrdinaryTransaction($transaction);
            app(TransactionStateGuard::class)->assertOrdinaryVoid($transaction);
            $transaction->delete();
        });

        return back()->with('success', __('lang.transaction_deleted'));
    }

    public function pay(Request $request, Transaction $transaction): RedirectResponse
    {
        $transaction = $this->personalTransaction($request, $transaction);
        $data = $request->validate(['account_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'payment_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'date_resolutions' => ['sometimes', 'array:payment_date'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399']]);
        $accounts = Account::query()->forFinanceScope($transaction->finance_scope_id);
        $this->personalWriteFence($request, fn () => app(SettleScheduledTransaction::class)->handle(
            $transaction, $accounts, $data['account_id'] ?? null, $data['payment_date'] ?? null,
            $request->input('scope_settings_version'), true, $data['date_resolutions'] ?? [],
        ));

        return back()->with('success', __('lang.transaction_paid'));
    }

    public function receipt(Request $request, Transaction $transaction): BinaryFileResponse
    {
        $transaction = $this->personalTransaction($request, $transaction);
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
        TransactionReceiptService $receiptService,
    ): RedirectResponse {
        $transaction = $this->personalTransaction($request, $transaction);
        $this->personalWriteFence($request, fn () => $receiptService->delete($transaction));

        return back()->with('success', __('lang.receipt_deleted'));
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters($query, array $filters): void
    {
        if (($filters['report_view'] ?? null) === '1') {
            $query->whereNull('transactions.deleted_at')
                ->where(function ($q): void {
                    $q->where(fn ($actual) => $actual->where('status', 'settled')->whereIn('type', ['income', 'expense']))
                        ->orWhere(fn ($planned) => $planned->whereIn('status', ['pending', 'upcoming'])
                            ->whereIn('type', ['upcoming_income', 'upcoming_expense']));
                })
                ->whereRaw('UPPER(TRIM(currency_snapshot)) = ?', [$filters['report_currency']]);
            if (! empty($filters['report_direction'])) {
                $query->whereIn('type', [$filters['report_direction'], 'upcoming_'.$filters['report_direction']]);
            }
            if (($filters['report_uncategorized'] ?? null) === '1') $query->whereNull('sub_category_id');
        }
        foreach (['type', 'account_id', 'sub_category_id'] as $filter) {
            if (! empty($filters[$filter])) {
                $query->where($filter, $filters[$filter]);
            }
        }

        if (! empty($filters['date_from'])) {
            $query->whereEffectiveDate('>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->whereEffectiveDate('<=', $filters['date_to']);
        }

        if (! empty($filters['search'])) {
            $search = '%'.trim((string) $filters['search']).'%';
            $query->where(function ($query) use ($search): void {
                $query->where('name', 'like', $search)
                    ->orWhere('reference', 'like', $search)
                    ->orWhere('description', 'like', $search);
            });
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, array<string, string>>
     */
    private function summary(int $scopeId, array $filters): array
    {
        $query = Transaction::query()->where('finance_scope_id', $scopeId)->with('account');
        $this->applyFilters($query, $filters);
        $empty = fn (): array => array_fill_keys(['income_total', 'expense_total', 'upcoming_income_total', 'upcoming_expense_total'], BigDecimal::zero());
        $totals = [];
        $unknown = 0;
        foreach ($query->get() as $transaction) {
            $currency = strtoupper($this->currencyReader->resolve($transaction) ?: 'UNKNOWN');
            if ($currency === 'UNKNOWN') {
                $unknown++;

                continue;
            }
            $totals[$currency] ??= $empty();
            $field = match (true) {
                $transaction->status === 'settled' && $transaction->type === TransactionType::Income->value => 'income_total',
                $transaction->status === 'settled' && $transaction->type === TransactionType::Expense->value => 'expense_total',
                in_array($transaction->status, ['pending', 'upcoming'], true) && $transaction->type === TransactionType::UpcomingIncome->value => 'upcoming_income_total',
                in_array($transaction->status, ['pending', 'upcoming'], true) && $transaction->type === TransactionType::UpcomingExpense->value => 'upcoming_expense_total',
                default => null,
            };
            if ($field !== null) {
                $totals[$currency][$field] = $totals[$currency][$field]->plus($transaction->amount);
            }
        }
        if ($totals === [] && $unknown === 0) {
            $totals[(string) (($filters['report_view'] ?? null) === '1' ? $filters['report_currency'] : config('finmanage.currency', 'VND'))] = $empty();
        }
        ksort($totals);
        $summaries = [];
        foreach ($totals as $currency => $values) {
            $values['balance'] = $values['income_total']->minus($values['expense_total']);
            $summaries[$currency] = array_map(fn (BigDecimal $value): string => (string) $value->toScale(3), $values);
        }

        return ['totals' => $summaries, 'unknown' => $unknown];
    }

    /**
     * @return Collection<int, SubCategory>
     */
    private function subCategoryOptions(int $scopeId)
    {
        return SubCategory::query()
            ->where('finance_scope_id', $scopeId)
            ->where('is_active', true)
            ->whereHas('category', fn ($query) => $query->where('finance_scope_id', $scopeId)->where('is_active', true)->whereNull('deleted_at'))
            ->with('category')
            ->orderBy('name')
            ->get()
            ->each(function (SubCategory $subCategory): void {
                $subCategory->setAttribute(
                    'display_name',
                    trim(($subCategory->category?->name ? $subCategory->category->name.' / ' : '').$subCategory->name),
                );
            });
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedData(Request $request, int $scopeId, ?Transaction $transaction = null): array
    {
        $accountRule = Rule::exists('accounts', 'id')->where('finance_scope_id', $scopeId);
        if (! $transaction || (int) $request->input('account_id') !== (int) $transaction->account_id) {
            $accountRule->where('is_active', true)->whereNull('deleted_at');
        }

        $subCategoryRule = Rule::exists('sub_categories', 'id')->where('finance_scope_id', $scopeId);
        if (! $transaction || (int) $request->input('sub_category_id') !== (int) $transaction->sub_category_id) {
            $subCategoryRule->where('is_active', true)->whereNull('deleted_at')
                ->where(fn ($query) => $query->whereExists(fn ($categories) => $categories
                    ->selectRaw('1')->from('categories')
                    ->whereColumn('categories.id', 'sub_categories.category_id')
                    ->where('categories.finance_scope_id', $scopeId)
                    ->where('categories.is_active', true)->whereNull('categories.deleted_at')));
        }

        $data = $request->validate([
            'expected_account_currency' => ['sometimes', 'nullable', 'string', 'size:3'],
            'account_id' => ['required', 'integer', $accountRule],
            'sub_category_id' => ['required', 'integer', $subCategoryRule],
            'type' => ['required', Rule::in(['income', 'expense', 'upcoming_income', 'upcoming_expense'])],
            'name' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'transaction_date' => [Rule::requiredIf(! in_array($request->input('type'), ['upcoming_income', 'upcoming_expense'], true)), 'nullable', 'date'],
            'due_date' => [Rule::requiredIf(in_array($request->input('type'), ['upcoming_income', 'upcoming_expense'], true)), 'nullable', 'date'],
            'date_resolutions' => ['sometimes', 'array:transaction_date,due_date'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399'],
            'reference' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'receipt' => ReceiptValidationRules::rules(),
        ]);
        $account = Account::withTrashed()->where('finance_scope_id', $scopeId)->findOrFail($data['account_id']);
        $precision = app(MoneyAmountPrecision::class);
        $precision->assertCompatibleAccount($transaction, $account);
        $precision->assertAllowed($data['amount'], $account->currency);

        $data['expected_account_currency'] ??= $account->currency;

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertOperationTransactionUpdateAllowed(Transaction $transaction, array $data): void
    {
        $link = $transaction->financeOperationLink()->first();

        if (! $link) {
            return;
        }

        $isPersonalOutflow = $link->role === FinanceOperationTransactionRole::PersonalOutflow;
        $keepsImmutableFields = $transaction->type === $data['type']
            && BigDecimal::of($transaction->amount)->isEqualTo((string) $data['amount'])
            && $transaction->transaction_date?->toDateString() === (string) $data['transaction_date']
            && $transaction->due_date?->toDateString() === ($data['due_date'] ?? null)
            && ($transaction->reference ?: null) === (($data['reference'] ?? null) ?: null);

        if (! $isPersonalOutflow || ! $keepsImmutableFields) {
            throw ValidationException::withMessages([
                'transaction' => __('lang.finance_operation_transaction_immutable'),
            ]);
        }
    }

    private function lockPersonalTransaction(int $scopeId, int $transactionId): Transaction
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::table('transactions')->where('finance_scope_id', $scopeId)
                ->where('id', $transactionId)->whereNull('deleted_at')->update(['id' => DB::raw('id')]);
        }

        return Transaction::query()->where('finance_scope_id', $scopeId)->lockForUpdate()->findOrFail($transactionId);
    }

    private function personalWriteFence(Request $request, callable $write, bool $checkSettingsVersion = false): mixed
    {
        $scopeId = (int) $this->personalScope($request)->id;

        return app(\App\Services\Scopes\ScopeWriteFence::class)->run(
            [$scopeId], function () use ($request, $write, $scopeId, $checkSettingsVersion) {
                if ($checkSettingsVersion) {
                    app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)
                        ->assertCurrent($scopeId, $request->input('scope_settings_version'));
                }

                return $write();
            },
            didWrite: fn (): bool => false, // Transaction model versions actual writes.
            authorizeBeforeConflict: fn () => abort_unless(FinanceScope::query()->whereKey($scopeId)
                ->where('owner_user_id', $request->user()->id)->lockForUpdate()->first(), 404),
        );
    }
}
