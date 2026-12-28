<?php

namespace App\Http\Controllers\Teams;

use App\Contracts\Auth\PermissionProvider;
use App\Enums\FinanceScopeType;
use App\Enums\TransactionType;
use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Teams\Concerns\ResolvesTeamFinanceScope;
use App\Http\Controllers\Teams\Concerns\ReadsTeamSnapshot;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Rules\ReceiptValidationRules;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\MoneyAmountPrecision;
use App\Services\Finance\OperationLegGuard;
use App\Services\Finance\TransactionCurrencyReader;
use App\Services\Finance\TransactionStateGuard;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use App\Services\Teams\TeamCurrencyGuard;
use App\Services\Teams\TeamTransactionSplitService;
use App\Services\TransactionReceiptService;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class TeamTransactionController extends Controller
{
    use ResolvesTeamFinanceScope;
    use ReadsTeamSnapshot;

    public function __construct(
        private readonly TeamTransactionSplitService $splitService,
        private readonly TransactionReceiptService $receiptService,
    ) {}

    public function index(Request $request, FinanceScope $team): Response
    {
        return $this->teamReadSnapshot($request, $team, 'transactions.view', fn (FinanceScope $current): Response => $this->listing($request, $current));
    }

    public function dateResolution(Request $request, FinanceScope $team): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i:s'], 'scope_settings_version' => ['required', 'integer', 'min:0']]);
        $team = $this->teamScope($request);
        return app(\App\Services\Scopes\ScopeWriteFence::class)->run([(int) $team->id], function () use ($team, $data) {
            app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $team->id, $data['scope_settings_version']);
            $zone = (string) FinanceScope::query()->findOrFail($team->id)->business_timezone;
            try {
                $midnights = \App\Services\Scopes\LocalDateAnchor::candidates($data['date'], $zone, '00:00:00');
                if (count($midnights) > 1 && $data['time'] !== '00:00:00') {
                    throw ValidationException::withMessages(['time' => __('lang.scope_date_choice_repeated_time')]);
                }
                return response()->json(['timezone' => $zone,
                    'date_exists' => \App\Services\Scopes\LocalDateAnchor::dateHasInstants($data['date'], $zone),
                    'midnight_candidates' => $midnights,
                    'candidates' => \App\Services\Scopes\LocalDateAnchor::candidates($data['date'], $zone, $data['time'])]);
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages(['date' => __('lang.business_timezone_unknown')]);
            }
        }, didWrite: fn (): bool => false,
            authorizeBeforeConflict: fn () => $this->lockWriteAccess($request, $team, 'transactions.view'));
    }

    private function listing(Request $request, FinanceScope $team): Response
    {
        $filters = $request->only(['type', 'account_id', 'search']);
        $query = Transaction::query()
            ->forFinanceScope($team)
            ->withTrashed()
            ->with(['account', 'subCategory.category', 'teamSplits.member:id,name,email', 'teamSplitRevisions.actor:id,name'])
            ->orderByEffectiveDate('desc')
            ->latest('id');
        app(CategoryScopeService::class)->includingArchived()->applyToTransactions($query, $request->user(), FinanceContext::team($team));
        $this->applyFilters($query, $filters);

        $items = $query->paginate(15)->withQueryString();
        $items->getCollection()->each(function (Transaction $transaction): void {
            $transaction->setAttribute('is_voided', $transaction->trashed());
            $transaction->setAttribute('resolved_currency', app(TransactionCurrencyReader::class)->resolve($transaction));
        });
        $summaryResult = $this->summary($team, $request, $filters);
        $summaries = $summaryResult['totals'];

        return Inertia::render('Teams/Transactions', [
            'team' => ['id' => $team->id, 'name' => $team->name, 'code' => $team->code],
            'items' => $items,
            'summary' => count($summaries) === 1 && $summaryResult['unknown'] === 0 ? reset($summaries) : null,
            'summary_by_currency' => $summaries,
            'unknown_currency_count' => $summaryResult['unknown'],
            'filters' => $filters,
            'accounts' => Account::query()->forFinanceScope($team)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'currency']),
            'sub_categories' => $this->subCategoryOptions($team, $request),
            'active_members' => FinanceScopeMember::query()
                ->where('finance_scope_id', $team->id)
                ->where('status', 'active')
                ->with('user:id,name,email')
                ->orderBy('user_id')
                ->get()
                ->map(fn (FinanceScopeMember $membership): array => [
                    'id' => $membership->user_id,
                    'name' => $membership->user?->name,
                    'email' => $membership->user?->email,
                ]),
            'can_manage' => $team->status === 'active' && $request->user()->can('transactions.create'),
            'can_create' => $team->status === 'active' && $request->user()->can('transactions.create'),
            'can_update' => $team->status === 'active' && $request->user()->can('transactions.update'),
            'can_delete' => $team->status === 'active' && $request->user()->can('transactions.delete'),
        ]);
    }

    public function store(Request $request, FinanceScope $team): RedirectResponse
    {
        $team = $this->teamScope($request);
        $data = $this->validatedData($request, $team->id);

        DB::transaction(function () use ($request, $team, $data): void {
            [$team, $grants] = $this->lockWriteAccess($request, $team, 'transactions.create');
            app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $team->id, $request->input('scope_settings_version'));
            app(ImportAuthorizationSnapshotGuard::class)->lockMasters([(int) $data['account_id']], [(int) $data['sub_category_id']], $grants);
            $data = $this->validatedData($request, $team->id);
            app(CategoryScopeService::class)->assertAllowsSubCategory($request->user(), (int) $data['sub_category_id'], FinanceContext::team($team));
            $account = Account::query()->where('finance_scope_id', $team->id)->findOrFail($data['account_id']);
            app(TeamCurrencyGuard::class)->assertWritable($team, $account->currency, 'account_id');
            $type = TransactionType::from($data['type']);
            $transaction = Transaction::query()->make([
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
                'finance_scope_id' => $team->id,
                'project_id' => null,
                'transaction_date' => $type->isUpcoming() ? null : $data['transaction_date'],
                'status' => $type->isUpcoming() ? 'upcoming' : 'settled',
            ]);

            $transaction->chooseDateResolutions($data['date_resolutions'] ?? [])->save();
            $this->splitService->replaceSplits($transaction, $this->splitInput($data), $request->user());
            $this->receiptService->store($transaction, $data['receipt'] ?? null);
        });

        return back()->with('success', __('lang.transaction_created'));
    }

    public function update(
        Request $request,
        FinanceScope $team,
        Transaction $transaction,
    ): RedirectResponse {
        $team = $this->teamScope($request);
        $transaction = $this->teamTransaction($request, $transaction);

        if ($transaction->financeOperationLink()->exists()) {
            return back()->withErrors([
                'transaction' => __('lang.finance_operation_transaction_immutable'),
            ]);
        }

        $data = $this->validatedData($request, $team->id, $transaction);
        app(TransactionStateGuard::class)->assertOrdinaryEdit($transaction, TransactionType::from($data['type']));

        DB::transaction(function () use ($request, $team, $transaction, $data): void {
            [$team, $grants] = $this->lockWriteAccess($request, $team, 'transactions.update');
            app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $team->id, $request->input('scope_settings_version'));
            $transaction = Transaction::query()->where('finance_scope_id', $team->id)->lockForUpdate()->findOrFail($transaction->id);
            app(ImportAuthorizationSnapshotGuard::class)->lockMasters([(int) $data['account_id']], array_map('intval', array_values(array_filter([
                $data['sub_category_id'], $transaction->sub_category_id,
            ]))), $grants);
            $categoryScope = app(CategoryScopeService::class);
            $categoryScope->authorizeTransaction($request->user(), $transaction, FinanceContext::team($team));
            $data = $this->validatedData($request, $team->id, $transaction);
            $categoryScope->assertAllowsSubCategory($request->user(), (int) $data['sub_category_id'], FinanceContext::team($team));
            app(OperationLegGuard::class)->assertOrdinaryTransaction($transaction);
            app(TransactionStateGuard::class)->assertOrdinaryEdit($transaction, TransactionType::from($data['type']));
            $version = (int) DB::table('team_transaction_split_revisions')->where('transaction_id', $transaction->id)
                ->orderByDesc('version')->lockForUpdate()->value('version');
            if ((int) $data['split_version'] !== $version) {
                throw ValidationException::withMessages(['split_version' => __('lang.team_split_version_stale')]);
            }
            $account = Account::withTrashed()->where('finance_scope_id', $team->id)->findOrFail($data['account_id']);
            app(TeamCurrencyGuard::class)->assertWritable($team, $account->currency, 'account_id');
            $type = TransactionType::from($data['type']);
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
                'transaction_date' => $type->isUpcoming() ? null : $data['transaction_date'],
                'status' => $type->isUpcoming() ? 'upcoming' : 'settled',
            ]);
            $this->splitService->replaceSplits($transaction, $this->splitInput($data), $request->user());
            $this->receiptService->store($transaction, $data['receipt'] ?? null);
        });

        return back()->with('success', __('lang.transaction_updated'));
    }

    public function pay(Request $request, FinanceScope $team, Transaction $transaction): RedirectResponse
    {
        $team = $this->teamScope($request);
        $transaction = $this->teamTransaction($request, $transaction);
        $data = $request->validate([
            'account_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'payment_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'date_resolutions' => ['sometimes', 'array:payment_date'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399'],
        ]);
        DB::transaction(function () use ($request, $team, $transaction, $data): void {
            [$team, $grants] = $this->lockWriteAccess($request, $team, 'transactions.update');
            $transaction = Transaction::query()->where('finance_scope_id', $team->id)->lockForUpdate()->findOrFail($transaction->id);
            app(ImportAuthorizationSnapshotGuard::class)->lockMasters([], [(int) $transaction->sub_category_id], $grants);
            app(CategoryScopeService::class)->authorizeTransaction($request->user(), $transaction, FinanceContext::team($team));
            app(\App\Actions\Transactions\SettleScheduledTransaction::class)->handle(
                $transaction, Account::query()->forFinanceScope($team), $data['account_id'] ?? null,
                $data['payment_date'] ?? null, $request->input('scope_settings_version'), true, $data['date_resolutions'] ?? [],
            );
        });

        return back()->with('success', __('lang.transaction_paid'));
    }

    public function receipt(Request $request, FinanceScope $team, Transaction $transaction): BinaryFileResponse
    {
        $transaction = $this->teamTransaction($request, $transaction);
        app(CategoryScopeService::class)->includingArchived()->authorizeTransaction($request->user(), $transaction, FinanceContext::team($team));
        $path = $transaction->receipt_path ? $this->receiptService->resolvePath($transaction->receipt_path, $transaction) : null;
        abort_if($path === null, 404);

        return response()->file($path, ['Content-Type' => $transaction->receipt_mime ?: 'application/octet-stream'])
            ->setContentDisposition('inline', basename($transaction->receipt_original_name ?: $path), 'receipt');
    }

    public function destroy(
        Request $request,
        FinanceScope $team,
        Transaction $transaction,
    ): RedirectResponse {
        $transaction = $this->teamTransaction($request, $transaction);

        DB::transaction(function () use ($transaction, $request, $team): void {
            [$team, $grants] = $this->lockWriteAccess($request, $team, 'transactions.delete');
            $locked = Transaction::query()->where('finance_scope_id', $team->id)->lockForUpdate()->findOrFail($transaction->id);
            app(ImportAuthorizationSnapshotGuard::class)->lockMasters([], [(int) $locked->sub_category_id], $grants);
            app(CategoryScopeService::class)->authorizeTransaction($request->user(), $locked, FinanceContext::team($team));
            app(OperationLegGuard::class)->assertOrdinaryTransaction($locked);
            app(TransactionStateGuard::class)->assertOrdinaryVoid($locked);
            $this->splitService->voidPendingSplits($locked, $request->user());
            $locked->delete();
        });

        return back()->with('success', __('lang.transaction_deleted'));
    }

    private function lockWriteAccess(Request $request, FinanceScope $team, string $permission): array
    {
        $team = FinanceScope::query()->lockForUpdate()->findOrFail($team->id);
        abort_unless($team->type === FinanceScopeType::Team && $team->status === 'active', 404);
        $guard = app(ImportAuthorizationSnapshotGuard::class);
        $grants = $guard->lockAndVerify($request->user(), (int) $team->id, 'sub_category_id');
        $active = FinanceScopeMember::query()->where('finance_scope_id', $team->id)
            ->where('user_id', $request->user()->id)->where('status', 'active')->exists();
        $userActive = User::query()->whereKey($request->user()->id)->where('status', 'active')->exists();
        abort_unless($active && $userActive && app(PermissionProvider::class)->canInScope($request->user(), $team, $permission)
            && app(ScopedPermissionReadLock::class)->allows($request->user(), $team, $permission), 403);

        return [$team, $grants];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        foreach (['type', 'account_id'] as $filter) {
            if (! empty($filters[$filter])) {
                $query->where($filter, $filters[$filter]);
            }
        }

        if (! empty($filters['search'])) {
            $search = '%'.trim((string) $filters['search']).'%';
            $query->where(fn (Builder $query) => $query
                ->where('name', 'like', $search)
                ->orWhere('reference', 'like', $search)
                ->orWhere('description', 'like', $search));
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, array<string, string>>
     */
    private function summary(FinanceScope $team, Request $request, array $filters): array
    {
        $query = Transaction::query()
            ->where('finance_scope_id', $team->id)
            ->where('status', 'settled')->with('account');
        app(CategoryScopeService::class)->applyToTransactions($query, $request->user(), FinanceContext::team($team));
        $this->applyFilters($query, $filters);
        $totals = [];
        $unknown = 0;
        $reader = app(TransactionCurrencyReader::class);
        foreach ($query->get() as $transaction) {
            $currency = strtoupper($reader->resolve($transaction) ?: 'UNKNOWN');
            if ($currency === 'UNKNOWN') {
                $unknown++;

                continue;
            }
            $totals[$currency] ??= ['income_total' => BigDecimal::zero(), 'expense_total' => BigDecimal::zero()];
            $field = match ($transaction->type) {
                'income' => 'income_total',
                'expense' => 'expense_total',
                default => null,
            };
            if ($field !== null) {
                $totals[$currency][$field] = $totals[$currency][$field]->plus($transaction->amount);
            }
        }
        if ($totals === [] && $unknown === 0) {
            $totals[(string) config('finmanage.currency', 'VND')] = ['income_total' => BigDecimal::zero(), 'expense_total' => BigDecimal::zero()];
        }
        ksort($totals);
        $summaries = [];
        foreach ($totals as $currency => $values) {
            $values['balance'] = $values['income_total']->minus($values['expense_total']);
            $summaries[$currency] = array_map(fn (BigDecimal $value): string => (string) $value->toScale(3), $values);
        }

        return ['totals' => $summaries, 'unknown' => $unknown];
    }

    private function subCategoryOptions(FinanceScope $team, Request $request)
    {
        $allowed = app(CategoryScopeService::class)->forUser($request->user(), FinanceContext::team($team))->allowedSubCategoryIds();

        return SubCategory::query()
            ->where('finance_scope_id', $team->id)
            ->whereIn('id', $allowed)
            ->where('is_active', true)
            ->whereHas('category', fn ($query) => $query->where('finance_scope_id', $team->id)->where('is_active', true)->whereNull('deleted_at'))
            ->with('category')
            ->orderBy('name')
            ->get()
            ->each(fn (SubCategory $subCategory) => $subCategory->setAttribute(
                'display_name',
                trim(($subCategory->category?->name ? $subCategory->category->name.' / ' : '').$subCategory->name),
            ));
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
            'account_id' => ['required', 'integer', $accountRule],
            'sub_category_id' => ['required', 'integer', $subCategoryRule],
            'type' => ['required', Rule::in(['income', 'expense', 'upcoming_income', 'upcoming_expense'])],
            'name' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'transaction_date' => ['required_unless:type,upcoming_income,upcoming_expense', 'nullable', 'date'],
            'due_date' => ['required_if:type,upcoming_income,upcoming_expense', 'nullable', 'date'],
            'date_resolutions' => ['sometimes', 'array:transaction_date,due_date'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399'],
            'reference' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'receipt' => ReceiptValidationRules::rules(),
            'splits_enabled' => ['sometimes', 'boolean'],
            'split_version' => $transaction ? ['required', 'integer', 'min:0'] : ['prohibited'],
            'split_mode' => ['nullable', Rule::in(['equal', 'custom'])],
            'select_all_members' => ['sometimes', 'boolean'],
            'participant_ids' => ['nullable', 'array'],
            'participant_ids.*' => ['integer'],
            'split_amounts' => ['nullable', 'array'],
            'split_amounts.*' => ['numeric', 'gt:0', 'decimal:0,3'],
        ]);
        $leaf = SubCategory::withTrashed()->with(['category' => fn ($query) => $query->withTrashed()])
            ->where('finance_scope_id', $scopeId)->findOrFail($data['sub_category_id']);
        $categoryType = str_contains((string) $data['type'], 'income') ? 'income' : 'expense';
        $ancestors = $leaf->ancestors()->withTrashed();
        if (DB::transactionLevel() > 0) {
            $ancestors->lockForUpdate();
        }
        $invalidAncestor = $ancestors->get()->contains(fn (SubCategory $ancestor) => ! $ancestor->is_active || $ancestor->trashed());
        if (! $leaf->category || $leaf->category->type !== $categoryType
            || $invalidAncestor
            || ((! $transaction || (int) $transaction->sub_category_id !== (int) $leaf->id) && $leaf->children()->exists())) {
            throw ValidationException::withMessages(['sub_category_id' => __('lang.sub_category_out_of_scope')]);
        }
        $account = Account::withTrashed()->where('finance_scope_id', $scopeId)->findOrFail($data['account_id']);
        $precision = app(MoneyAmountPrecision::class);
        $precision->assertCompatibleAccount($transaction, $account);
        $precision->assertAllowed($data['amount'], $account->currency);
        foreach ($data['split_amounts'] ?? [] as $key => $amount) {
            $precision->assertAllowed($amount, $account->currency, 'split_amounts.'.$key);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function splitInput(array $data): array
    {
        return [
            'enabled' => $data['splits_enabled'] ?? false,
            'mode' => $data['split_mode'] ?? null,
            'select_all' => $data['select_all_members'] ?? false,
            'participant_ids' => $data['participant_ids'] ?? [],
            'amounts' => $data['split_amounts'] ?? [],
        ];
    }
}
