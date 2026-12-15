<?php

namespace App\Queries;

use App\Finance\FinanceContext;
use App\Models\Project;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\TransactionCurrencyReader;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class ProjectTransactionQuery
{
    public function __construct(private readonly CategoryScopeService $categoryScopeService) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{items: LengthAwarePaginator, summary: array<string, string>|null, summary_by_currency: array<string, array<string, string>>}
     */
    public function handle(User $user, Project $project, array $filters = []): array
    {
        $context = FinanceContext::project($project);
        $allowedSubCategoryIds = $this->categoryScopeService->includingArchived()->forUser($user, $context)->allowedSubCategoryIds();
        $query = Transaction::query()
            ->forProject($project)
            ->withTrashed()
            ->with(['account', 'subCategory.category'])
            ->orderBy('transaction_date')
            ->orderBy('id');

        $this->applyCategoryScope($query, $allowedSubCategoryIds);

        if (! empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }

        if (! empty($filters['account_id'])) {
            $query->where('account_id', $filters['account_id']);
        }

        if (! empty($filters['search'])) {
            $search = '%'.trim((string) $filters['search']).'%';
            $query->where(function (Builder $scope) use ($search): void {
                $scope->where('name', 'like', $search)
                    ->orWhere('reference', 'like', $search)
                    ->orWhere('description', 'like', $search);
            });
        }

        $summaryBase = (clone $query)->whereNull('transactions.deleted_at')->where('status', 'settled');
        $currencyReader = app(TransactionCurrencyReader::class);
        $totals = [];
        $unknownCount = 0;
        foreach ($summaryBase->get() as $transaction) {
            $field = match ($transaction->type) {
                'income' => 'income_total',
                'expense' => 'expense_total',
                default => null,
            };
            if ($field !== null) {
                $currency = $currencyReader->historical($transaction);
                if ($currency === 'UNKNOWN') {
                    $unknownCount++;
                    continue;
                }
                $totals[$currency] ??= ['income_total' => BigDecimal::zero(), 'expense_total' => BigDecimal::zero()];
                $totals[$currency][$field] = $totals[$currency][$field]->plus($transaction->amount);
            }
        }
        if ($totals === [] && $unknownCount === 0) {
            $totals[(string) config('finmanage.currency', 'VND')] = ['income_total' => BigDecimal::zero(), 'expense_total' => BigDecimal::zero()];
        }
        ksort($totals);
        $summaries = [];
        foreach ($totals as $currency => $values) {
            $values['balance'] = $values['income_total']->minus($values['expense_total']);
            $summaries[$currency] = array_map(fn (BigDecimal $value): string => (string) $value->toScale(3), $values);
        }

        return [
            'items' => $query->paginate(15)->withQueryString()->through(fn (Transaction $transaction): array => [
                'id' => $transaction->id,
                'name' => $transaction->name,
                'type' => $transaction->type,
                'status' => $transaction->status,
                'is_voided' => $transaction->trashed(),
                'amount' => $transaction->amount,
                'resolved_currency' => $currencyReader->historical($transaction),
                'transaction_date' => $transaction->transaction_date?->toDateString(),
                'due_date' => $transaction->due_date?->toDateString(),
                'reference' => $transaction->reference,
                'description' => $transaction->description,
                'receipt_path' => $transaction->receipt_path,
                'account' => $transaction->account ? [
                    'id' => $transaction->account->id,
                    'name' => $transaction->account->name,
                ] : null,
                'project_sub_category' => $transaction->subCategory ? [
                    'id' => $transaction->subCategory->id,
                    'name' => $transaction->subCategory->name,
                    'category' => $transaction->subCategory->category?->name,
                ] : null,
            ]),
            'summary' => $unknownCount === 0 && count($summaries) === 1 ? reset($summaries) : null,
            'summary_by_currency' => $summaries,
            'unknown_currency_count' => $unknownCount,
        ];
    }

    /**
     * @param  list<int>  $allowedSubCategoryIds
     */
    private function applyCategoryScope(Builder $query, array $allowedSubCategoryIds): Builder
    {
        if ($allowedSubCategoryIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('sub_category_id', $allowedSubCategoryIds);
    }
}
