<?php

namespace App\Queries;

use App\Enums\TransactionType;
use App\Finance\FinanceContext;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\TransactionCurrencyReader;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class TransactionReportQuery
{
    public function __construct(private readonly CategoryScopeService $categoryScopeService) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{items: LengthAwarePaginator, summary: ?array<string, string>, summary_by_currency: array<string, array<string, string>>}
     */
    public function handle(User $user, array $filters = [], bool $historical = false, bool $includeVoidedInList = false, ?FinanceContext $context = null): array
    {
        $query = $this->filtered($user, $filters, $historical, $context);
        $reader = app(TransactionCurrencyReader::class);
        $currencyOf = fn (Transaction $transaction): string => $historical
            ? $reader->historical($transaction) : strtoupper($reader->resolve($transaction) ?: 'UNKNOWN');
        $unknownCount = 0;
        $totals = [];
        foreach ((clone $query)->get() as $transaction) {
            $type = $transaction->type;
            $status = $transaction->status;
            $field = match (true) {
                $type === TransactionType::Income->value && ($status === 'settled' || (! $historical && $status === 'paid')) => 'income_total',
                $type === TransactionType::Expense->value && ($status === 'settled' || (! $historical && $status === 'paid')) => 'expense_total',
                $type === TransactionType::UpcomingIncome->value && in_array($status, ['upcoming', 'pending'], true) => 'upcoming_income_total',
                $type === TransactionType::UpcomingExpense->value && in_array($status, ['upcoming', 'pending'], true) => 'upcoming_expense_total',
                default => null,
            };
            if ($field === null) {
                continue;
            }
            $currency = $currencyOf($transaction);
            if ($currency === 'UNKNOWN') {
                $unknownCount++;

                continue;
            }
            $totals[$currency] ??= array_fill_keys(['income_total', 'expense_total', 'upcoming_income_total', 'upcoming_expense_total'], BigDecimal::zero());
            $totals[$currency][$field] = $totals[$currency][$field]->plus($transaction->amount);
        }
        if ($totals === [] && $unknownCount === 0) {
            $totals[(string) config('finmanage.currency', 'VND')] = array_fill_keys(['income_total', 'expense_total', 'upcoming_income_total', 'upcoming_expense_total'], BigDecimal::zero());
        }
        ksort($totals);
        $summaries = [];
        foreach ($totals as $currency => $values) {
            $values['balance'] = $values['income_total']->minus($values['expense_total']);
            $summaries[$currency] = array_map(fn (BigDecimal $value): string => (string) $value->toScale(3), $values);
        }
        // Voided entries belong in account history. The summary above counts active entries only.
        $items = $query->when($includeVoidedInList, fn (Builder $rows) => $rows->withTrashed())->paginate(15)->withQueryString();
        $items->getCollection()->each(fn (Transaction $transaction) => $transaction->setAttribute('resolved_currency', $currencyOf($transaction)));

        return [
            'items' => $items,
            'unknown_currency_count' => $unknownCount,
            'summary' => $unknownCount === 0 && count($summaries) === 1 ? reset($summaries) : null,
            'summary_by_currency' => $summaries,
        ];
    }

    public function filtered(User $user, array $filters, bool $historical, ?FinanceContext $context = null): Builder
    {
        if ($context === null) {
            throw new \InvalidArgumentException('Transaction reports require an explicit finance context.');
        }
        $query = Transaction::query()
            ->with(['account:id,name,currency', 'subCategory.category'])
            ->latest('transaction_date')->latest('id');
        $scope = $historical ? $this->categoryScopeService->includingArchived() : $this->categoryScopeService;
        $scope->applyToTransactions($query, $user, $context);

        if (! empty($filters['date_from'])) {
            $query->whereDate('transaction_date', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->whereDate('transaction_date', '<=', $filters['date_to']);
        }

        if (! empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }

        if (! empty($filters['account_id'])) {
            $query->where('account_id', $filters['account_id']);
        }

        if (! empty($filters['sub_category_id'])) {
            $query->where('sub_category_id', $filters['sub_category_id']);
        }

        if (! empty($filters['currency'])) {
            $currency = strtoupper(trim((string) $filters['currency']));
            if ($currency === 'UNKNOWN') {
                $query->where(fn (Builder $q) => $q->whereNull('currency_snapshot')->orWhereRaw("TRIM(currency_snapshot) = ''"));
            } else {
                $query->whereRaw('UPPER(TRIM(currency_snapshot)) = ?', [$currency]);
            }
        }

        if (! empty($filters['search'])) {
            $search = '%'.trim((string) $filters['search']).'%';
            $query->where(function ($query) use ($search): void {
                $query->where('name', 'like', $search)
                    ->orWhere('reference', 'like', $search)
                    ->orWhere('description', 'like', $search);
            });
        }

        return $query;
    }
}
