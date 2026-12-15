<?php

namespace App\Http\Controllers\Projects;

use App\Enums\TransactionType;
use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Models\Budget;
use App\Models\Project;
use App\Models\Transaction;
use App\Services\Finance\BudgetProgress;
use App\Services\Finance\BudgetCategoryGuard;
use App\Services\Auth\CategoryScopeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProjectBudgetController extends Controller
{
    public function __construct(
        private readonly CategoryScopeService $categoryScopeService,
    ) {}

    public function index(Request $request, Project $project): Response
    {
        $context = FinanceContext::project($project);
        $allowedSubCategoryIds = $this->categoryScopeService->includingArchived()->forUser($request->user(), $context)->allowedSubCategoryIds();
        $allowedSubCategories = $this->categoryScopeService->includingArchived()->allowedSubCategories($request->user(), $context, 'expense');
        $budgets = Budget::query()
            ->forProject($project)
            ->with(['subCategory.category'])
            ->tap(fn (Builder $query): Builder => $this->applyBudgetScope($query, $allowedSubCategoryIds))
            ->orderBy('period_start')
            ->orderBy('id')
            ->get()
            ->map(fn (Budget $budget): array => $this->serializeBudget($request, $project, $budget, $allowedSubCategoryIds));

        return Inertia::render('Projects/Budgets', [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'code' => $project->code,
                'status' => $project->status,
            ],
            'budgets' => $budgets,
            'project_sub_categories' => $allowedSubCategories
                ->filter(fn (array $subCategory): bool => (int) $subCategory['project_id'] === (int) $project->id)
                ->values(),
        ]);
    }

    public function store(Request $request, Project $project): RedirectResponse
    {
        $data = $this->validatedData($request);
        $localCategoryId = (int) $data['sub_category_id'];
        $this->categoryScopeService->assertAllowsProjectSubCategory($request->user(), FinanceContext::project($project), $localCategoryId, 'sub_category_id');
        app(BudgetCategoryGuard::class)->assertAssignable($localCategoryId, null, 'sub_category_id');
        $periodStart = Carbon::parse($data['period_start'])->startOfMonth()->toDateString();
        $scopeKey = Budget::scopeKeyFor($project->id, $localCategoryId);
        $budget = Budget::withTrashed()
            ->whereDate('period_start', $periodStart)
            ->where('scope_key', $scopeKey)
            ->first();

        if ($budget && ! $budget->trashed()) {
            throw ValidationException::withMessages([
                'category' => __('validation.unique', ['attribute' => 'category']),
            ]);
        }

        if (! $budget) {
            $budget = new Budget([
                'created_by_user_id' => $request->user()->id,
                'period_start' => $periodStart,
                'scope_key' => $scopeKey,
            ]);
        } elseif ($budget->trashed()) {
            app(BudgetProgress::class)->currencyForWrite($budget, $data['currency_snapshot'] ?? null, $data['amount']);
            $budget->restore();
        }

        $budget->fill([
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
            'sub_category_id' => $localCategoryId,
            'scope_key' => $scopeKey,
            'period_start' => $periodStart,
            'amount' => $data['amount'],
            'currency_snapshot' => app(BudgetProgress::class)->currencyForWrite($budget, $data['currency_snapshot'] ?? null, $data['amount']),
            'is_active' => $data['is_active'] ?? true,
        ])->save();

        return back()->with('success', __('lang.budget_created'));
    }

    public function update(Request $request, Project $project, Budget $budget): RedirectResponse
    {
        $this->authorizeProjectBudget($request, $project, $budget);

        $data = $this->validatedData($request);
        $localCategoryId = (int) $data['sub_category_id'];
        $this->categoryScopeService->includingArchived()->assertAllowsProjectSubCategory($request->user(), FinanceContext::project($project), $localCategoryId, 'sub_category_id');
        app(BudgetCategoryGuard::class)->assertAssignable($localCategoryId, $budget->sub_category_id, 'sub_category_id');
        $periodStart = Carbon::parse($data['period_start'])->startOfMonth()->toDateString();
        $scopeKey = Budget::scopeKeyFor($project->id, $localCategoryId);
        $duplicate = Budget::withTrashed()
            ->whereKeyNot($budget->id)
            ->whereDate('period_start', $periodStart)
            ->where('scope_key', $scopeKey)
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'category' => __('validation.unique', ['attribute' => 'category']),
            ]);
        }

        $budget->update([
            'sub_category_id' => $localCategoryId,
            'scope_key' => $scopeKey,
            'period_start' => $periodStart,
            'amount' => $data['amount'],
            'currency_snapshot' => app(BudgetProgress::class)->currencyForWrite($budget, $data['currency_snapshot'] ?? null, $data['amount']),
            'is_active' => $data['is_active'] ?? true,
        ]);

        return back()->with('success', __('lang.budget_updated'));
    }

    public function destroy(Request $request, Project $project, Budget $budget): RedirectResponse
    {
        $this->authorizeProjectBudget($request, $project, $budget);

        $budget->delete();

        return back()->with('success', __('lang.budget_deleted'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedData(Request $request): array
    {
        return $request->validate([
            'global_sub_category_id' => ['prohibited'],
            'project_sub_category_id' => ['prohibited'],
            'sub_category_id' => ['required', 'integer', 'exists:sub_categories,id'],
            'period_start' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'currency_snapshot' => ['nullable', 'string', 'in:VND,USD'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    /**
     * @param  list<int>  $allowedSubCategoryIds
     */
    private function applyBudgetScope(Builder $query, array $allowedSubCategoryIds): Builder
    {
        if ($allowedSubCategoryIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('sub_category_id', $allowedSubCategoryIds);
    }

    /**
     * @param  list<int>  $allowedSubCategoryIds
     * @return array<string, mixed>
     */
    private function serializeBudget(Request $request, Project $project, Budget $budget, array $allowedSubCategoryIds): array
    {
        $start = $budget->period_start->copy()->startOfMonth()->toDateString();
        $end = $budget->period_start->copy()->endOfMonth()->toDateString();
        $used = Transaction::query()
            ->forProject($project)
            ->where('type', TransactionType::Expense->value)
            ->where('status', 'settled')
            ->whereDate('transaction_date', '>=', $start)
            ->whereDate('transaction_date', '<=', $end)
            ->tap(fn (Builder $query): Builder => $this->applyStrictTransactionScope($query, $allowedSubCategoryIds))
            ->where('sub_category_id', $budget->sub_category_id)
            ->with('account')->get();

        return [
            'id' => $budget->id,
            'sub_category_id' => $budget->sub_category_id,
            'project_sub_category' => $budget->subCategory ? [
                'id' => $budget->subCategory->id,
                'name' => $budget->subCategory->name,
                'category' => $budget->subCategory->category?->name,
            ] : null,
            'period_start' => $budget->period_start->toDateString(),
            'amount' => $budget->amount,
            'is_active' => $budget->is_active,
            ...app(BudgetProgress::class)->calculate($budget, $used),
        ];
    }

    /**
     * @param  list<int>  $allowedSubCategoryIds
     */
    private function applyStrictTransactionScope(Builder $query, array $allowedSubCategoryIds): Builder
    {
        if ($allowedSubCategoryIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('sub_category_id', $allowedSubCategoryIds);
    }

    private function authorizeProjectBudget(Request $request, Project $project, Budget $budget): void
    {
        abort_unless((int) $budget->project_id === (int) $project->id
            && (int) $budget->finance_scope_id === (int) $project->finance_scope_id
            && $budget->sub_category_id, 404);

        $this->categoryScopeService->includingArchived()->authorizeSubCategory(
            $request->user(),
            (int) $budget->sub_category_id,
            FinanceContext::project($project),
        );
    }
}
