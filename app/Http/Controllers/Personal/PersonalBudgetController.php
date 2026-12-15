<?php

namespace App\Http\Controllers\Personal;

use App\Enums\TransactionType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Personal\Concerns\ResolvesPersonalFinanceScope;
use App\Models\Budget;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Services\Finance\BudgetProgress;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PersonalBudgetController extends Controller
{
    use ResolvesPersonalFinanceScope;

    public function index(Request $request): Response
    {
        $scope = $this->personalScope($request);
        $budgets = Budget::query()
            ->forFinanceScope($scope)
            ->with(['subCategory.category' => fn ($query) => $query->withTrashed()])
            ->orderByDesc('period_start')
            ->get()
            ->map(function (Budget $budget) use ($scope): array {
                $start = $budget->period_start->copy()->startOfMonth()->toDateString();
                $end = $budget->period_start->copy()->endOfMonth()->toDateString();
                $used = Transaction::query()
                    ->where('finance_scope_id', $scope->id)
                    ->where('type', TransactionType::Expense->value)
                    ->where('status', 'settled')
                    ->where('sub_category_id', $budget->sub_category_id)
                    ->whereDate('transaction_date', '>=', $start)
                    ->whereDate('transaction_date', '<=', $end)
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

        return Inertia::render('Personal/Budgets', [
            'scope' => ['id' => $scope->id, 'type' => $scope->type->value],
            'budgets' => $budgets,
            'sub_categories' => $this->expenseSubCategories($scope->id),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $scope = $this->personalScope($request);
        $data = $this->validatedData($request, $scope->id);
        $this->assertBudgetSubCategory($scope->id, (int) $data['sub_category_id']);
        $periodStart = Carbon::parse($data['period_start'])->startOfMonth()->toDateString();
        $scopeKey = Budget::scopeKeyFor(null, (int) $data['sub_category_id']);
        $budget = Budget::withTrashed()
            ->where('finance_scope_id', $scope->id)
            ->whereDate('period_start', $periodStart)
            ->where('scope_key', $scopeKey)
            ->first();

        if (! $budget) {
            $budget = new Budget([
                'finance_scope_id' => $scope->id,
                'period_start' => $periodStart,
                'scope_key' => $scopeKey,
            ]);
            $budget->created_by_user_id = $request->user()->id;
        } elseif ($budget->trashed()) {
            app(BudgetProgress::class)->currencyForWrite($budget, $data['currency_snapshot'] ?? null, $data['amount']);
            $budget->restore();
        }

        $budget->fill([
            'project_id' => null,
            'finance_scope_id' => $scope->id,
            'sub_category_id' => (int) $data['sub_category_id'],
            'scope_key' => $scopeKey,
            'period_start' => $periodStart,
            'amount' => $data['amount'],
            'currency_snapshot' => app(BudgetProgress::class)->currencyForWrite($budget, $data['currency_snapshot'] ?? null, $data['amount']),
            'is_active' => $data['is_active'] ?? true,
        ])->save();

        return back()->with('success', __('lang.budget_created'));
    }

    public function update(Request $request, Budget $budget): RedirectResponse
    {
        $scope = $this->personalScope($request);
        $budget = $this->personalBudget($request, $budget);
        $data = $this->validatedData($request, $scope->id);
        $this->assertBudgetSubCategory($scope->id, (int) $data['sub_category_id'], $budget);
        $periodStart = Carbon::parse($data['period_start'])->startOfMonth()->toDateString();
        $scopeKey = Budget::scopeKeyFor(null, (int) $data['sub_category_id']);
        $duplicate = Budget::withTrashed()
            ->where('finance_scope_id', $scope->id)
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
            'finance_scope_id' => $scope->id,
            'sub_category_id' => (int) $data['sub_category_id'],
            'scope_key' => $scopeKey,
            'period_start' => $periodStart,
            'amount' => $data['amount'],
            'currency_snapshot' => app(BudgetProgress::class)->currencyForWrite($budget, $data['currency_snapshot'] ?? null, $data['amount']),
            'is_active' => $data['is_active'] ?? true,
        ]);

        return back()->with('success', __('lang.budget_updated'));
    }

    public function destroy(Request $request, Budget $budget): RedirectResponse
    {
        $this->personalBudget($request, $budget)->delete();

        return back()->with('success', __('lang.budget_deleted'));
    }

    private function assertBudgetSubCategory(int $scopeId, int $subCategoryId, ?Budget $existing = null): void
    {
        $subCategory = SubCategory::withTrashed()->with(['category' => fn ($query) => $query->withTrashed()])
            ->where('finance_scope_id', $scopeId)->find($subCategoryId);
        $category = $subCategory?->category;
        $unchanged = $existing && (int) $existing->sub_category_id === $subCategoryId;
        if (! $subCategory || ! $category || (int) $category->finance_scope_id !== $scopeId || $category->type !== 'expense'
            || (! $unchanged && ($subCategory->trashed() || ! $subCategory->is_active || $category->trashed() || ! $category->is_active))) {
            throw ValidationException::withMessages(['sub_category_id' => __('lang.sub_category_out_of_scope')]);
        }
    }

    private function expenseSubCategories(int $scopeId)
    {
        return SubCategory::query()
            ->where('finance_scope_id', $scopeId)
            ->where('is_active', true)
            ->whereHas('category', fn ($query) => $query->where('type', 'expense')->where('is_active', true))
            ->with('category')
            ->orderBy('name')
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedData(Request $request, int $scopeId): array
    {
        return $request->validate([
            'sub_category_id' => ['required', 'integer', Rule::exists('sub_categories', 'id')->where('finance_scope_id', $scopeId)],
            'period_start' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'currency_snapshot' => ['nullable', 'string', 'in:VND,USD'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }
}
