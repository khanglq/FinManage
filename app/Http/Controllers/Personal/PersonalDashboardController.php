<?php

namespace App\Http\Controllers\Personal;

use App\Enums\TransactionType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Personal\Concerns\ResolvesPersonalFinanceScope;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\Transaction;
use App\Services\Finance\TransactionCurrencyReader;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PersonalDashboardController extends Controller
{
    use ResolvesPersonalFinanceScope;

    public function __invoke(Request $request): Response
    {
        return $this->personalReadSnapshot($request, fn (FinanceScope $scope): Response => $this->dashboard($request, $scope));
    }

    private function dashboard(Request $request, FinanceScope $scope): Response
    {
        $accounts = Account::withTrashed()->forFinanceScope($scope)->get();
        $transactions = Transaction::query()->forFinanceScope($scope)->with('account')->get();
        $empty = fn (): array => array_fill_keys(['opening_balance', 'income_total', 'expense_total', 'upcoming_income_total', 'upcoming_expense_total'], BigDecimal::zero());
        $totals = [];
        $unknownAccountCurrencyCount = 0;
        $unknownCurrencyCount = 0;
        foreach ($accounts as $account) {
            $currency = strtoupper(trim((string) $account->currency));
            if ($currency === '' || $currency === 'UNKNOWN') {
                $unknownAccountCurrencyCount++;

                continue;
            }
            $totals[$currency] ??= $empty();
            $totals[$currency]['opening_balance'] = $totals[$currency]['opening_balance']->plus($account->opening_balance);
        }
        $currencyReader = app(TransactionCurrencyReader::class);
        foreach ($transactions as $transaction) {
            $currency = $currencyReader->historical($transaction);
            if ($currency === 'UNKNOWN') {
                $unknownCurrencyCount++;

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
        if ($totals === [] && $unknownCurrencyCount === 0 && $unknownAccountCurrencyCount === 0 && $scope->currency_code) {
            $totals[$scope->currency_code] = $empty();
        }
        ksort($totals);
        $summaries = [];
        foreach ($totals as $currency => $values) {
            $values['balance'] = $values['opening_balance']->plus($values['income_total'])->minus($values['expense_total']);
            $summaries[$currency] = array_map(fn (BigDecimal $value): string => (string) $value->toScale(3), $values);
            if ($unknownCurrencyCount > 0 || $unknownAccountCurrencyCount > 0) {
                $summaries[$currency]['balance'] = null;
            }
        }

        return Inertia::render('Personal/Dashboard', [
            'calendar_only' => $request->routeIs('personal.finance.calendar.index'),
            'scope' => [
                'id' => $scope->id,
                'type' => $scope->type->value,
                'name' => $scope->name,
                'owner_user_id' => $scope->owner_user_id,
            ],
            'summary' => count($summaries) === 1 && $unknownCurrencyCount === 0 && $unknownAccountCurrencyCount === 0 ? reset($summaries) : null,
            'summary_by_currency' => $summaries,
            'unknown_currency_count' => $unknownCurrencyCount,
            'unknown_account_currency_count' => $unknownAccountCurrencyCount,
            'recent_transactions' => Transaction::query()
                ->forFinanceScope($scope)
                ->with(['account', 'subCategory.category'])
                ->orderByEffectiveDate('desc')->latest('id')
                ->limit(8)
                ->get(),
            'calendar_events' => Transaction::query()
                ->forFinanceScope($scope)
                ->with(['account:id,name', 'subCategory.category:id,name'])
                ->orderByEffectiveDate()->orderBy('id')
                ->get(['id', 'name', 'transaction_date', 'due_date', 'amount', 'type', 'status', 'account_id', 'sub_category_id', 'currency_snapshot'])
                ->map(fn (Transaction $transaction): array => [
                    'id' => $transaction->id,
                    'title' => $transaction->name,
                    'name' => $transaction->name,
                    'start' => $transaction->effectiveDate()?->toDateString(),
                    'amount' => $transaction->amount,
                    'type' => $transaction->type,
                    'status' => $transaction->status,
                    'account_id' => $transaction->account_id,
                    'account' => $transaction->account?->name,
                    'category' => $transaction->subCategory?->category?->name,
                    'sub_category' => $transaction->subCategory?->name,
                    'currency' => $currencyReader->historical($transaction),
                ]),
            'calendar_payment_accounts' => Account::query()->forFinanceScope($scope)->where('is_active', true)
                ->orderBy('name')->get(['id', 'name', 'currency', 'is_active']),
        ]);
    }
}
