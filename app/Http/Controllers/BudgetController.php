<?php

namespace App\Http\Controllers;

use App\Enums\TransactionType;
use App\Models\Budget;
use App\Models\Transaction;
use App\Services\Finance\BudgetProgress;
use App\Services\Finance\BudgetCategoryGuard;
use App\Services\Auth\CategoryScopeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class BudgetController extends Controller
{
    public function index(Request $request, CategoryScopeService $categoryScopeService): Response
    {
        $categoryScopeService = $categoryScopeService->includingArchived();
        $allowedSubCategoryIds = $categoryScopeService->forUser($request->user())->allowedSubCategoryIds();
        $budgets = Budget::query()
            ->global()
            ->whereIn('sub_category_id', $allowedSubCategoryIds)
            ->with('subCategory.category')
            ->orderByDesc('period_start')
            ->get()
            ->map(function (Budget $budget) use ($request, $categoryScopeService): array {
                $start = $budget->period_start->copy()->startOfMonth()->toDateString();
                $end = $budget->period_start->copy()->startOfMonth()->addMonth()->toDateString();
                $used = $categoryScopeService->applyToTransactions(Transaction::query(), $request->user())
                    ->where('type', TransactionType::Expense->value)
                    ->where('status', 'settled')
                    ->where('sub_category_id', $budget->sub_category_id)
                    ->where('transaction_date', '>=', $start)
                    ->where('transaction_date', '<', $end)
                    ->with('account')->get();

                return [
                    'id' => $budget->id,
                    'sub_category_id' => $budget->sub_category_id,
                    'sub_category' => $budget->subCategory,
                    'period_start' => $budget->period_start->toDateString(),
                    'amount' => $budget->amount,
                    'is_active' => $budget->is_active,
                    ...app(BudgetProgress::class)->calculate($budget, $used),
                ];
            });

        return Inertia::render('Budgets/Index', [
            'budgets' => $budgets,
            'sub_categories' => $categoryScopeService->allowedSubCategories($request->user(), 'expense'),
        ]);
    }

    public function store(Request $request, CategoryScopeService $categoryScopeService): RedirectResponse
    {
        $data = $this->validatedData($request);
        $categoryScopeService->assertAllowsSubCategory($request->user(), (int) $data['sub_category_id']);
        app(BudgetCategoryGuard::class)->assertAssignable((int) $data['sub_category_id'], null, 'sub_category_id');

        $periodStart = Carbon::parse($data['period_start'])->startOfMonth()->toDateString();
        $scopeKey = Budget::scopeKeyFor(null, (int) $data['sub_category_id']);
        $budget = Budget::withTrashed()
            ->whereDate('period_start', $periodStart)
            ->where('scope_key', $scopeKey)
            ->first();
        if ($budget && ! Budget::withTrashed()->global()->whereKey($budget->getKey())->exists()) {
            throw ValidationException::withMessages([
                'sub_category_id' => __('validation.unique', ['attribute' => 'sub category']),
            ]);
        }
        if (! $budget) {
            $budget = new Budget([
                'finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
                'period_start' => $periodStart,
                'scope_key' => $scopeKey,
            ]);
            $budget->created_by_user_id = $request->user()->id;
        } elseif ($budget->trashed()) {
            app(BudgetProgress::class)->currencyForWrite($budget, $data['currency_snapshot'] ?? null, $data['amount']);
            $budget->restore();
        }
        $budget->fill([
            'finance_scope_id' => app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'project_id' => null,
            'sub_category_id' => (int) $data['sub_category_id'],
            'scope_key' => $scopeKey,
            'period_start' => $periodStart,
            'amount' => $data['amount'],
            'currency_snapshot' => app(BudgetProgress::class)->currencyForWrite($budget, $data['currency_snapshot'] ?? null, $data['amount']),
            'is_active' => $data['is_active'] ?? true,
        ])->save();

        return back()->with('success', __('lang.budget_created'));
    }

    public function update(
        Request $request,
        Budget $budget,
        CategoryScopeService $categoryScopeService,
    ): RedirectResponse {
        abort_unless(Budget::query()->global()->whereKey($budget->getKey())->exists(), 404);

        $categoryScopeService = $categoryScopeService->includingArchived();
        $categoryScopeService->authorizeSubCategory($request->user(), (int) $budget->sub_category_id);
        $data = $this->validatedData($request);
        $categoryScopeService->assertAllowsSubCategory($request->user(), (int) $data['sub_category_id']);
        app(BudgetCategoryGuard::class)->assertAssignable((int) $data['sub_category_id'], (int) $budget->sub_category_id, 'sub_category_id');
        $periodStart = $budget->periodStartForEdit($data['period_start']);
        $scopeKey = Budget::scopeKeyFor(null, (int) $data['sub_category_id']);
        $duplicate = Budget::withTrashed()
            ->whereKeyNot($budget->id)
            ->whereDate('period_start', $periodStart)
            ->where('scope_key', $scopeKey)
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'sub_category_id' => __('validation.unique', ['attribute' => 'sub category']),
            ]);
        }

        $budget->update([
            'project_id' => null,
            'sub_category_id' => (int) $data['sub_category_id'],
            'scope_key' => $scopeKey,
            'period_start' => $periodStart,
            'amount' => $data['amount'],
            'currency_snapshot' => app(BudgetProgress::class)->currencyForWrite($budget, $data['currency_snapshot'] ?? null, $data['amount']),
            'is_active' => $data['is_active'] ?? true,
        ]);

        return back()->with('success', __('lang.budget_updated'));
    }

    public function destroy(
        Request $request,
        Budget $budget,
        CategoryScopeService $categoryScopeService,
    ): RedirectResponse {
        abort_unless(Budget::query()->global()->whereKey($budget->getKey())->exists(), 404);

        $categoryScopeService = $categoryScopeService->includingArchived();
        $categoryScopeService->authorizeSubCategory($request->user(), (int) $budget->sub_category_id);
        $budget->delete();

        return back()->with('success', __('lang.budget_deleted'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedData(Request $request): array
    {
        return $request->validate([
            'sub_category_id' => ['required', 'integer', 'exists:sub_categories,id'],
            'period_start' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'currency_snapshot' => ['nullable', 'string', 'in:VND,USD'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }
}
