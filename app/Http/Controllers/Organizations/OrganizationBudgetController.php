<?php

namespace App\Http\Controllers\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Models\Budget;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Transaction;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\BudgetCategoryGuard;
use App\Services\Finance\BudgetProgress;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use App\Services\Organizations\OrganizationMemberAccessGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class OrganizationBudgetController extends Controller
{
    public function index(Request $request, FinanceScope $organization, CategoryScopeService $categories): Response
    {
        $member = FinanceScopeMember::where('finance_scope_id', $organization->id)->where('user_id', $request->user()->id)->where('status', 'active')->exists();
        abort_unless($request->user()->status === 'active' && $member && app(PermissionProvider::class)->canInScope($request->user(), $organization, 'budgets.view'), 403);
        $context = FinanceContext::organization($organization);
        $categories = $categories->includingArchived();
        $allowed = $categories->forUser($request->user(), $context)->allowedSubCategoryIds();
        $budgets = Budget::query()->where('finance_scope_id', $organization->id)->whereNull('project_id')->whereIn('sub_category_id', $allowed)
            ->with('subCategory.category')->orderByDesc('period_start')->get()->map(function (Budget $budget) use ($organization): array {
                $start = $budget->period_start->copy()->startOfMonth()->toDateString();
                $end = $budget->period_start->copy()->startOfMonth()->addMonth()->toDateString();
                $used = Transaction::query()->where('finance_scope_id', $organization->id)->whereNull('project_id')
                    ->where('type', 'expense')->where('status', 'settled')->where('sub_category_id', $budget->sub_category_id)
                    ->where('transaction_date', '>=', $start)->where('transaction_date', '<', $end)->with('account')->get();
                return ['id' => $budget->id, 'sub_category_id' => $budget->sub_category_id, 'sub_category' => $budget->subCategory,
                    'period_start' => $budget->period_start->toDateString(), 'amount' => $budget->amount, 'is_active' => $budget->is_active,
                    ...app(BudgetProgress::class)->calculate($budget, $used)];
            });
        return Inertia::render('Budgets/Index', ['budgets' => $budgets,
            'sub_categories' => $categories->allowedSubCategories($request->user(), $context, 'expense'),
            'budgetBasePath' => '/organizations/'.rawurlencode($organization->code).'/budgets']);
    }

    public function store(Request $request, FinanceScope $organization): RedirectResponse
    {
        $this->write($request, $organization, 'budgets.create', function (FinanceScope $scope) use ($request): void {
            $data = $this->validatedData($request);
            $id = (int) $data['sub_category_id'];
            $this->lockCategory($request, $scope, [$id]);
            app(CategoryScopeService::class)->assertAllowsCommonSubCategory($request->user(), FinanceContext::organization($scope), $id);
            app(BudgetCategoryGuard::class)->assertAssignable($id, null, 'sub_category_id');
            $period = Carbon::parse($data['period_start'])->startOfMonth()->toDateString();
            $key = Budget::scopeKeyFor(null, $id);
            $budget = Budget::withTrashed()->whereDate('period_start', $period)->where('scope_key', $key)->lockForUpdate()->first();
            if ($budget && ((int) $budget->finance_scope_id !== (int) $scope->id || ! $budget->trashed())) $this->duplicate();
            if (! $budget) $budget = new Budget(['created_by_user_id' => $request->user()->id, 'period_start' => $period, 'scope_key' => $key]);
            if ($budget->trashed()) {
                app(BudgetProgress::class)->currencyForWrite($budget, $data['currency_snapshot'] ?? null, $data['amount']);
                $budget->restore();
            }
            $budget->fill(['finance_scope_id' => $scope->id, 'project_id' => null, 'sub_category_id' => $id,
                'scope_key' => $key, 'period_start' => $period, 'amount' => $data['amount'],
                'currency_snapshot' => app(BudgetProgress::class)->currencyForWrite($budget, $data['currency_snapshot'] ?? null, $data['amount']),
                'is_active' => $data['is_active'] ?? true])->save();
        });
        return back()->with('success', __('lang.budget_created'));
    }

    public function update(Request $request, FinanceScope $organization, Budget $budget): RedirectResponse
    {
        $this->write($request, $organization, 'budgets.update', function (FinanceScope $scope) use ($request, $budget): void {
            $data = $this->validatedData($request);
            $id = (int) $data['sub_category_id'];
            abort_unless((int) $budget->finance_scope_id === (int) $scope->id && $budget->project_id === null, 404);
            $previousCategory = (int) $budget->sub_category_id;
            $this->lockCategory($request, $scope, [$previousCategory, $id]);
            $budget = $this->lockedBudget($scope, $budget);
            if ((int) $budget->sub_category_id !== $previousCategory) throw ValidationException::withMessages(['sub_category_id' => __('lang.sub_category_out_of_scope')]);
            $categories = app(CategoryScopeService::class)->includingArchived();
            $context = FinanceContext::organization($scope);
            $categories->authorizeSubCategory($request->user(), (int) $budget->sub_category_id, $context);
            $categories->assertAllowsCommonSubCategory($request->user(), $context, $id);
            app(BudgetCategoryGuard::class)->assertAssignable($id, (int) $budget->sub_category_id, 'sub_category_id');
            $period = Carbon::parse($data['period_start'])->startOfMonth()->toDateString();
            $key = Budget::scopeKeyFor(null, $id);
            if (Budget::withTrashed()->whereKeyNot($budget->id)->whereDate('period_start', $period)->where('scope_key', $key)->exists()) $this->duplicate();
            $budget->update(['sub_category_id' => $id, 'scope_key' => $key, 'period_start' => $period, 'amount' => $data['amount'],
                'currency_snapshot' => app(BudgetProgress::class)->currencyForWrite($budget, $data['currency_snapshot'] ?? null, $data['amount']),
                'is_active' => $data['is_active'] ?? true]);
        });
        return back()->with('success', __('lang.budget_updated'));
    }

    public function destroy(Request $request, FinanceScope $organization, Budget $budget): RedirectResponse
    {
        $this->write($request, $organization, 'budgets.delete', function (FinanceScope $scope) use ($request, $budget): void {
            abort_unless((int) $budget->finance_scope_id === (int) $scope->id && $budget->project_id === null, 404);
            $previousCategory = (int) $budget->sub_category_id;
            $this->lockCategory($request, $scope, [$previousCategory]);
            $budget = $this->lockedBudget($scope, $budget);
            if ((int) $budget->sub_category_id !== $previousCategory) throw ValidationException::withMessages(['sub_category_id' => __('lang.sub_category_out_of_scope')]);
            app(CategoryScopeService::class)->includingArchived()->authorizeSubCategory($request->user(), (int) $budget->sub_category_id, FinanceContext::organization($scope));
            $budget->delete();
        });
        return back()->with('success', __('lang.budget_deleted'));
    }

    private function write(Request $request, FinanceScope $organization, string $permission, callable $callback): mixed
    {
        return DB::transaction(function () use ($request, $organization, $permission, $callback) {
            if (DB::getDriverName() === 'sqlite') DB::table('finance_scopes')->where('id', $organization->id)->update(['id' => DB::raw('id')]);
            return $callback(app(OrganizationMemberAccessGuard::class)->lock($request->user(), $organization, $permission));
        });
    }

    private function lockCategory(Request $request, FinanceScope $scope, array $ids): void
    {
        $guard = app(ImportAuthorizationSnapshotGuard::class);
        $guard->lockMasters([], $ids, $guard->lockAndVerify($request->user(), (int) $scope->id, 'sub_category_id'));
    }

    private function lockedBudget(FinanceScope $scope, Budget $budget): Budget
    {
        return Budget::query()->where('finance_scope_id', $scope->id)->whereNull('project_id')->lockForUpdate()->findOrFail($budget->id);
    }

    private function validatedData(Request $request): array
    {
        return $request->validate(['sub_category_id' => ['required', 'integer', 'exists:sub_categories,id'], 'period_start' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'], 'currency_snapshot' => ['nullable', 'string', 'in:VND,USD'],
            'is_active' => ['sometimes', 'boolean']]);
    }

    private function duplicate(): never
    {
        throw ValidationException::withMessages(['sub_category_id' => __('validation.unique', ['attribute' => 'sub category'])]);
    }
}
