<?php

namespace App\Http\Controllers\Personal;

use App\Enums\TransactionType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Personal\Concerns\ResolvesPersonalFinanceScope;
use App\Models\Transaction;
use App\Services\Finance\TransactionCurrencyReader;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class PersonalReportController extends Controller
{
    use ResolvesPersonalFinanceScope;

    public function index(Request $request): Response
    {
        $scope = $this->personalScope($request);
        $transactions = Transaction::query()
            ->forFinanceScope($scope)
            ->where('status', 'settled')
            ->whereIn('type', [TransactionType::Income->value, TransactionType::Expense->value])
            ->with(['subCategory.category', 'account'])
            ->get();

        $known = $transactions->filter(fn (Transaction $transaction): bool => $this->currency($transaction) !== 'UNKNOWN');
        $unknownCount = $transactions->count() - $known->count();
        $groups = $known->groupBy(fn (Transaction $transaction): string => $this->currency($transaction));
        if ($transactions->isEmpty()) {
            $groups->put((string) config('finmanage.currency', 'VND'), collect());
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

        return Inertia::render('Personal/Reports', [
            'scope' => ['id' => $scope->id, 'type' => $scope->type->value],
            'rows' => $rows,
            'summary' => $unknownCount === 0 && count($summaries) === 1 ? reset($summaries) : null,
            'summary_by_currency' => $summaries,
            'unknown_currency_count' => $unknownCount,
        ]);
    }

    private function currency(Transaction $transaction): string
    {
        return app(TransactionCurrencyReader::class)->historical($transaction);
    }

    private function totals(Collection $transactions): array
    {
        $income = BigDecimal::zero();
        $expense = BigDecimal::zero();
        foreach ($transactions as $transaction) {
            if ($transaction->type === TransactionType::Income->value) {
                $income = $income->plus($transaction->amount);
            } elseif ($transaction->type === TransactionType::Expense->value) {
                $expense = $expense->plus($transaction->amount);
            }
        }

        return ['income_total' => (string) $income->toScale(3), 'expense_total' => (string) $expense->toScale(3)];
    }
}
