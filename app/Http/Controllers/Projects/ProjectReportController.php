<?php

namespace App\Http\Controllers\Projects;

use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Transaction;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\TransactionCurrencyReader;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class ProjectReportController extends Controller
{
    public function __construct(private readonly CategoryScopeService $categoryScopeService) {}

    public function index(Request $request, Project $project): Response
    {
        $transactions = $this->transactions($request, $project);
        $known = $transactions->filter(fn (Transaction $transaction): bool => $this->currency($transaction) !== 'UNKNOWN');
        $unknownCount = $transactions->count() - $known->count();
        $groups = $known->groupBy(fn (Transaction $transaction): string => $this->currency($transaction));
        if ($transactions->isEmpty()) {
            $groups->put((string) config('finmanage.currency', 'VND'), collect());
        }
        $summaries = $groups->sortKeys()->map(fn (Collection $items): array => $this->summary($items))->all();

        return Inertia::render('Projects/Reports', [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'code' => $project->code,
                'status' => $project->status,
            ],
            'unknown_currency_count' => $unknownCount,
            'summary' => $unknownCount === 0 && count($summaries) === 1 ? reset($summaries) : null,
            'summary_by_currency' => $summaries,
            'project_category_rows' => $this->categoryRows($known, 'subCategory'),
        ]);
    }

    private function transactions(Request $request, Project $project): Collection
    {
        $context = FinanceContext::project($project);
        return Transaction::query()
            ->forProject($project)
            ->where('status', 'settled')
            ->whereIn('type', ['income', 'expense'])
            ->tap(fn (Builder $query) => $this->categoryScopeService->includingArchived()
                ->applyToTransactions($query, $request->user(), $context))
            ->with(['account', 'subCategory.category'])
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->get();
    }

    private function summary(Collection $transactions): array
    {
        $incomeTotal = BigDecimal::zero();
        $expenseTotal = BigDecimal::zero();
        foreach ($transactions as $transaction) {
            if ($transaction->type === 'income') {
                $incomeTotal = $incomeTotal->plus($transaction->amount);
            } elseif ($transaction->type === 'expense') {
                $expenseTotal = $expenseTotal->plus($transaction->amount);
            }
        }

        return [
            'income_total' => (string) $incomeTotal->toScale(3),
            'expense_total' => (string) $expenseTotal->toScale(3),
            'net_total' => (string) $incomeTotal->minus($expenseTotal)->toScale(3),
            'transactions_count' => $transactions->count(),
        ];
    }

    private function categoryRows(Collection $transactions, string $relation): Collection
    {
        return $transactions
            ->filter(fn (Transaction $transaction): bool => $transaction->{$relation} !== null)
            ->groupBy(fn (Transaction $transaction): string => $transaction->{$relation}->id.'|'.$this->currency($transaction))
            ->map(function (Collection $items) use ($relation): array {
                /** @var Transaction $first */
                $first = $items->first();
                $subCategory = $first->{$relation};
                $totals = $this->summary($items);

                return [
                    'sub_category_id' => $subCategory->id,
                    'currency' => $this->currency($first),
                    'category' => $subCategory->category?->name,
                    'sub_category' => $subCategory->name,
                    ...$totals,
                ];
            })
            ->sortBy(fn (array $row): string => ($row['category'] ?? '').'|'.($row['sub_category'] ?? ''))
            ->values();
    }

    private function currency(Transaction $transaction): string
    {
        return app(TransactionCurrencyReader::class)->historical($transaction);
    }
}
