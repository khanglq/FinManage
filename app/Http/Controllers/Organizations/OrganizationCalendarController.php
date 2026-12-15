<?php

namespace App\Http\Controllers\Organizations;

use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Models\FinanceScope;
use App\Models\Transaction;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\TransactionCurrencyReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class OrganizationCalendarController extends Controller
{
    public function index(Request $request, FinanceScope $organization, CategoryScopeService $categories): Response
    {
        return Inertia::render('Calendar/Index', ['events' => $this->eventData($request, $organization, $categories)]);
    }

    public function events(Request $request, FinanceScope $organization, CategoryScopeService $categories): JsonResponse
    {
        return response()->json($this->eventData($request, $organization, $categories));
    }

    private function eventData(Request $request, FinanceScope $organization, CategoryScopeService $categories): array
    {
        $dates = $request->validate(['start' => ['nullable', 'date_format:Y-m-d'], 'end' => ['nullable', 'date_format:Y-m-d']]);
        $query = Transaction::query()->forFinanceScope($organization)->with(['account', 'subCategory.category'])
            ->when(! empty($dates['start']), fn ($query) => $query->whereDate('transaction_date', '>=', $dates['start']))
            ->when(! empty($dates['end']), fn ($query) => $query->whereDate('transaction_date', '<=', $dates['end']))
            ->orderBy('transaction_date')->orderBy('id');
        $categories->includingArchived()->applyToTransactions($query, $request->user(), FinanceContext::organization($organization));

        return $query->get()->map(fn (Transaction $transaction): array => [
            'id' => $transaction->id,
            'title' => $transaction->name,
            'start' => $transaction->transaction_date->toDateString(),
            'amount' => $transaction->amount,
            'currency' => app(TransactionCurrencyReader::class)->resolve($transaction) ?? 'UNKNOWN',
            'type' => $transaction->type,
            'status' => $transaction->status,
            'account' => $transaction->account?->name,
            'category' => $transaction->subCategory?->category?->name,
            'sub_category' => $transaction->subCategory?->name,
        ])->all();
    }
}
