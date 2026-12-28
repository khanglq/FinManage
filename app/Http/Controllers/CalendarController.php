<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use App\Enums\FinanceScopeType;
use App\Finance\FinanceContext;
use App\Models\FinanceScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CalendarController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Calendar/Index', [
            'events' => $this->eventData($request),
        ]);
    }

    public function events(Request $request): JsonResponse
    {
        return response()->json($this->eventData($request));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function eventData(Request $request): array
    {
        $scope = $request->attributes->get('financeScope');
        abort_unless($scope instanceof FinanceScope && $scope->type === FinanceScopeType::Organization, 404);
        return Transaction::query()
            ->withinCategoryScope($request->user(), FinanceContext::organization($scope))
            ->with(['account', 'subCategory.category'])
            ->when($request->filled('start'), fn ($query) => $query->whereEffectiveDate('>=', (string) $request->string('start')))
            ->when($request->filled('end'), fn ($query) => $query->whereEffectiveDate('<=', (string) $request->string('end')))
            ->orderBy('transaction_date')
            ->get()
            ->map(fn (Transaction $transaction): array => [
                'id' => $transaction->id,
                'title' => $transaction->name,
                'start' => $transaction->effectiveDate()?->toDateString(),
                'amount' => $transaction->amount,
                'currency' => app(\App\Services\Finance\TransactionCurrencyReader::class)->historical($transaction),
                'type' => $transaction->type,
                'status' => $transaction->status,
                'account' => $transaction->account?->name,
                'category' => $transaction->subCategory?->category?->name,
                'sub_category' => $transaction->subCategory?->name,
            ])
            ->all();
    }
}
