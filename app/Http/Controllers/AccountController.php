<?php

namespace App\Http\Controllers;

use App\Actions\Accounts\DeleteAccount;
use App\Enums\FinanceScopeType;
use App\Enums\TransactionType;
use App\Finance\FinanceContext;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\Transaction;
use App\Models\User;
use App\Queries\TransactionReportQuery;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\AccountBalanceSummary;
use App\Services\Finance\TransactionCurrencyReader;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class AccountController extends Controller
{
    public function index(Request $request): Response
    {
        $scope = $request->attributes->get('financeScope');
        $context = FinanceContext::organization($scope);
        $canViewTransactions = $request->user()->can('transactions.view');
        $accounts = Account::query()
            ->forFinanceScope($scope)
            ->withCount(['transactions' => fn ($query) => app(CategoryScopeService::class)->includingArchived()->applyToTransactions($query, $request->user(), $context)])
            ->orderBy('name')
            ->get()
            ->map(fn (Account $account): array => [
                'id' => $account->id,
                'name' => $account->name,
                'account_number' => $account->account_number,
                ...($canViewTransactions ? $account->reportAmountsFor($request->user(), null, null, $context) : []),
                'transactions_count' => $canViewTransactions ? $account->transactions_count : null,
                'description' => $account->description,
                'type' => $account->type,
                'currency' => $account->currency,
                'is_active' => $account->is_active,
            ]);

        return Inertia::render('Accounts/Index', [
            'accounts' => $accounts,
            'balance_total' => app(AccountBalanceSummary::class)->total($accounts),
            'accountBasePath' => $this->basePath($request),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedData($request);

        DB::transaction(function () use ($request, $data): void {
            $scope = $this->lockAccess($request, 'accounts.create');
            Account::create([...$data, 'created_by_user_id' => $request->user()->id, 'finance_scope_id' => $scope->id]);
        });

        return back()->with('success', __('lang.account_created'));
    }

    public function show(Request $request, Account $account, TransactionReportQuery $query): Response
    {
        $this->authorizeAccount($request, $account);
        $context = FinanceContext::organization($request->attributes->get('financeScope'));

        $report = $query->handle($request->user(), [
            ...$request->only(['date_from', 'date_to', 'type', 'sub_category_id', 'search']),
            'account_id' => $account->id,
        ], historical: true, includeVoidedInList: true, context: $context);

        $activity = $this->monthlyActivity($request, $account);

        return Inertia::render('Accounts/Show', [
            'account' => [
                'id' => $account->id,
                'name' => $account->name,
                'account_number' => $account->account_number,
                ...$account->reportAmountsFor($request->user(),
                    $request->input('date_from'), $request->input('date_to'), $context, true,
                    $request->only(['type', 'sub_category_id', 'search'])),
                'description' => $account->description,
                'type' => $account->type,
                'currency' => $account->currency,
                'is_active' => $account->is_active,
            ],
            'filters' => $request->only(['date_from', 'date_to', 'type', 'sub_category_id', 'search']),
            'monthly_activity' => $activity['rows'],
            'activity_currency_issue' => $activity['currency_issue'],
            'accountBasePath' => $this->basePath($request),
            ...$report,
        ]);
    }

    public function update(Request $request, Account $account): RedirectResponse
    {
        $data = $this->validatedData($request);
        DB::transaction(function () use ($request, $account, $data): void {
            $scope = $this->lockAccess($request, 'accounts.update', $account);
            $account = Account::query()->forFinanceScope($scope)->lockForUpdate()->findOrFail($account->id);
            if (! BigDecimal::of((string) $account->opening_balance)->isEqualTo((string) $data['opening_balance'])) {
                $amounts = $account->reportAmountsFor($request->user(), null, null, FinanceContext::organization($scope));
                abort_unless(array_key_exists('opening_balance', $amounts) && $amounts['opening_balance'] !== null, 403);
            }
            $account->update($data);
        });

        return back()->with('success', __('lang.account_updated'));
    }

    public function destroy(Request $request, Account $account, DeleteAccount $deleteAccount): RedirectResponse
    {
        DB::transaction(function () use ($request, $account, $deleteAccount): void {
            $scope = $this->lockAccess($request, 'accounts.delete', $account);
            $deleteAccount->handle(Account::query()->forFinanceScope($scope)->lockForUpdate()->findOrFail($account->id));
        });

        return back()->with('success', __('lang.account_deleted'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedData(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'account_number' => ['nullable', 'string', 'max:255'],
            'opening_balance' => ['required', 'numeric', 'decimal:0,3'],
            'description' => ['nullable', 'string'],
            'type' => ['nullable', 'string', 'max:255'],
            'currency' => ['nullable', 'string', 'size:3'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    private function authorizeAccount(Request $request, Account $account): void
    {
        abort_unless(Account::withTrashed()->forFinanceScope($request->attributes->get('financeScope'))->whereKey($account->getKey())->exists(), 404);
    }

    private function basePath(Request $request): string
    {
        $scope = $request->attributes->get('financeScope');

        return '/organizations/'.rawurlencode($scope->code);
    }

    private function lockAccess(Request $request, string $permission, ?Account $account = null): FinanceScope
    {
        $scope = FinanceScope::query()->lockForUpdate()->findOrFail($request->attributes->get('financeScope')->id);
        abort_unless($scope->type === FinanceScopeType::Organization && $scope->status === 'active', 404);
        $guard = app(ImportAuthorizationSnapshotGuard::class);
        $grants = $guard->lockAndVerify($request->user(), (int) $scope->id, 'account');
        $member = $scope->members()->where('user_id', $request->user()->id)->where('status', 'active')->exists();
        $active = User::query()->whereKey($request->user()->id)->where('status', 'active')->exists();
        abort_unless($member && $active && app(ScopedPermissionReadLock::class)->allows($request->user(), $scope, $permission), 403);
        if ($account) {
            $guard->lockMasters([(int) $account->id], [], $grants);
        }

        return $scope;
    }

    /**
     * @return array{rows: array<int, array<string, string>>, currency_issue: bool}
     */
    private function monthlyActivity(Request $request, Account $account): array
    {
        $scope = $request->attributes->get('financeScope');
        try {
            $firstMonth = app(\App\Services\Scopes\BusinessClock::class)
                ->localInstant($scope?->business_timezone)->startOfMonth()->subMonths(5);
        } catch (\InvalidArgumentException) {
            abort(409, __('lang.business_timezone_unknown'));
        }
        $transactions = app(CategoryScopeService::class)->includingArchived()->applyToTransactions(
            Transaction::query(), $request->user(), FinanceContext::organization($request->attributes->get('financeScope')))
            ->where('account_id', $account->id)
            ->where('status', 'settled')
            ->whereIn('type', [TransactionType::Income->value, TransactionType::Expense->value])
            ->where('transaction_date', '>=', $firstMonth->toDateString())
            ->where('transaction_date', '<', $firstMonth->addMonths(6)->toDateString())
            ->get(['type', 'amount', 'currency_snapshot', 'transaction_date']);
        $currency = strtoupper(trim((string) $account->currency));
        $reader = app(TransactionCurrencyReader::class);
        if ($currency === '' || $transactions->contains(fn (Transaction $transaction): bool => $reader->historical($transaction) !== $currency)) {
            return ['rows' => [], 'currency_issue' => true];
        }

        $rows = collect(range(0, 5))
            ->map(function (int $offset) use ($firstMonth, $transactions): array {
                $month = $firstMonth->addMonths($offset);
                $items = $transactions->filter(
                    fn (Transaction $transaction): bool => $transaction->transaction_date->format('Y-m') === $month->format('Y-m'),
                );
                $sum = fn (string $type): BigDecimal => $items->where('type', $type)->reduce(
                    fn (BigDecimal $total, Transaction $transaction): BigDecimal => $total->plus((string) $transaction->getRawOriginal('amount')), BigDecimal::zero());
                $income = $sum(TransactionType::Income->value);
                $expense = $sum(TransactionType::Expense->value);

                return [
                    'month' => $month->format('Y-m'),
                    'income' => (string) $income->toScale(3),
                    'expense' => (string) $expense->toScale(3),
                    'net' => (string) $income->minus($expense)->toScale(3),
                ];
            })
            ->all();

        return ['rows' => $rows, 'currency_issue' => false];
    }
}
