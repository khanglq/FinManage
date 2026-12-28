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
use App\Contracts\Auth\PermissionProvider;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Infrastructure\Auth\CategoryScopeSnapshotLock;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\User;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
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

    public function dateResolution(Request $request, Project $project): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i:s'], 'scope_settings_version' => ['required', 'integer', 'min:0']]);
        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $project, $data) {
            [$project, $scope] = app(\App\Services\Projects\ProjectScopeWriteLock::class)->acquire($project, false);
            app(\App\Services\Projects\ProjectMemberAccessGuard::class)->assertActiveScope($scope);
            $active = \App\Models\FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
                ->where('user_id', $request->user()->id)->where('status', 'active')->lockForUpdate()->exists();
            abort_unless($active && app(\App\Services\Projects\ProjectAccessService::class)->canAccess($request->user(), $project)
                && app(\App\Contracts\Auth\PermissionProvider::class)->canInScope($request->user(), $scope, 'budgets.view')
                && app(\App\Infrastructure\Auth\ScopedPermissionReadLock::class)->allows($request->user(), $scope, 'budgets.view'), 403);
            app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $scope->id, $data['scope_settings_version']);
            try {
                $zone = (string) $scope->business_timezone;
                $midnights = \App\Services\Scopes\LocalDateAnchor::candidates($data['date'], $zone, '00:00:00');
                if (count($midnights) > 1 && $data['time'] !== '00:00:00') {
                    throw ValidationException::withMessages(['time' => __('lang.scope_date_choice_repeated_time')]);
                }
                return response()->json(['timezone' => $zone,
                    'date_exists' => \App\Services\Scopes\LocalDateAnchor::dateHasInstants($data['date'], $zone),
                    'midnight_candidates' => $midnights,
                    'candidates' => \App\Services\Scopes\LocalDateAnchor::candidates($data['date'], $zone, $data['time'])]);
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages(['date' => __('lang.business_timezone_unknown')]);
            }
        }, 3);
    }

    public function index(Request $request, Project $project): Response
    {
        $context = FinanceContext::project($project);
        $allowedSubCategoryIds = $this->categoryScopeService->includingArchived()->forUser($request->user(), $context)->allowedSubCategoryIds();
        $allowedSubCategories = $this->categoryScopeService->includingArchived()->allowedSubCategories($request->user(), $context, 'expense');
        $budgets = $this->budgetRows($request, $project, $allowedSubCategoryIds);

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

    private function budgetRows(Request $request, Project $project, array $allowedSubCategoryIds, ?string $period = null): Collection
    {
        $startPeriod = $period ? Carbon::createFromFormat('!Y-m', $period)->startOfMonth() : null;
        return Budget::query()
            ->forProject($project)
            ->with(['subCategory.category'])
            ->tap(fn (Builder $query): Builder => $this->applyBudgetScope($query, $allowedSubCategoryIds))
            ->when($startPeriod, fn (Builder $query, Carbon $start) => $query->whereDate('period_start', '>=', $start->toDateString())
                ->whereDate('period_start', '<=', $start->copy()->endOfMonth()->toDateString()))
            ->orderBy('period_start')
            ->orderBy('id')
            ->get()
            ->map(fn (Budget $budget): array => $this->serializeBudget($request, $project, $budget, $allowedSubCategoryIds));
    }

    private function reportRows(Request $request, Project $project, ?string $period): Collection
    {
        $ids = $this->categoryScopeService->includingArchived()->forUser($request->user(), FinanceContext::project($project))->allowedSubCategoryIds();
        return $this->budgetRows($request, $project, $ids, $period)->map(function (array $row): array {
            $over = $row['used'] === null ? null : BigDecimal::of($row['used'])->minus($row['amount']);
            if ($over?->isNegative()) $over = BigDecimal::zero();
            $sub = $row['project_sub_category'];
            return [...$row, 'over_budget' => $over === null ? null : (string) $over->toScale(3),
                'sub_category' => $sub ? ['name' => $sub['name'], 'category' => ['name' => $sub['category']]] : null];
        });
    }

    public function report(Request $request, Project $project): Response
    {
        $filters = $request->validate(['period' => ['nullable', 'date_format:Y-m']]);
        $base = '/projects/'.rawurlencode($project->code);
        return Inertia::render('Personal/BudgetReport', [
            'filters' => $filters, 'rows' => $this->reportRows($request, $project, $filters['period'] ?? null),
            'report_path' => $base.'/reports/budgets', 'hub_path' => $base.'/reports/hub',
            'budgets_path' => $base.'/budgets', 'budgets_label' => 'budgets',
            'can_export' => app(PermissionProvider::class)->canInScope($request->user(), $project->financeScope, 'reports.export'),
        ]);
    }

    public function reportExport(Request $request, Project $project): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $request->validate(['period' => ['nullable', 'date_format:Y-m']]);
        return response()->streamDownload(function () use ($request, $project): void {
            DB::transaction(function () use ($request, $project): void {
                $current = Project::query()->findOrFail($project->id);
                $scopeId = (int) $current->finance_scope_id;
                $parentId = (int) FinanceScope::query()->whereKey($scopeId)->value('parent_scope_id');
                abort_unless($scopeId > 0 && $parentId > 0, 404);
                $ids = array_values(array_unique([$scopeId, $parentId])); sort($ids, SORT_NUMERIC);
                foreach ($ids as $id) FinanceScope::query()->lockForUpdate()->findOrFail($id);
                $scope = FinanceScope::query()->findOrFail($scopeId);
                abort_unless((int) $scope->parent_scope_id === $parentId, 409);
                $actor = User::query()->whereKey($request->user()?->id)->where('status', 'active')->lockForUpdate()->first();
                abort_unless($actor && FinanceScopeMember::query()->where('finance_scope_id', $scopeId)->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->exists(), 404);
                $permissions = app(ScopedPermissionReadLock::class);
                abort_unless($permissions->allows($actor, $scope, 'reports.categories.view') && $permissions->allows($actor, $scope, 'budgets.view') && $permissions->allows($actor, $scope, 'reports.export'), 403);
                abort_if($scope->active_change_id !== null, 409, __('lang.scope_change_in_progress'));
                app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($actor, $scopeId);
                abort_unless(app(CategoryScopeSnapshotLock::class)->matches($scopeId), 409);
                $current->setRelation('financeScope', $scope);
                $request->setUserResolver(fn () => $actor);
                $filters = $request->validate(['period' => ['nullable', 'date_format:Y-m']]);
                $rows = $this->reportRows($request, $current, $filters['period'] ?? null);
                $safe = static function (?string $value): string { $value ??= ''; return preg_match('/^[\s\x00-\x1f]*[=+@\-]/u', $value) ? "'".$value : $value; };
                $out = fopen('php://output', 'wb');
                fputcsv($out, [__('lang.month'), __('lang.category'), __('lang.sub_category'), __('lang.status'), __('lang.budget_amount'), __('lang.currency'), __('lang.used'), __('lang.remaining'), __('lang.budget_over_amount'), __('lang.budget_report_issue')], escape: '');
                foreach ($rows as $row) {
                    fputcsv($out, [substr($row['period_start'], 0, 7), $safe($row['sub_category']['category']['name'] ?? null), $safe($row['sub_category']['name'] ?? null),
                        $row['is_active'] ? __('lang.status_active') : __('lang.status_inactive'), $row['amount'], $row['currency'] ?? 'UNKNOWN', $row['used'] ?? '',
                        $row['remaining'] ?? '', $row['over_budget'] ?? '', match ($row['progress_issue']) { 'missing_snapshot' => __('lang.budget_resolve_snapshot'), 'currency_mismatch' => __('lang.budget_resolve_mismatch'), 'budget_currency_missing' => __('lang.budget_resolve_currency'), default => '' }], escape: '');
                }
                fclose($out);
            });
        }, 'project-budget-report.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function store(Request $request, Project $project): RedirectResponse
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $project): RedirectResponse {
            [$project] = app(\App\Services\Projects\ProjectScopeWriteLock::class)->acquire($project, false);
            app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $project->finance_scope_id, $request->input('scope_settings_version'));
            $data = $this->validatedData($request);
            $localCategoryId = (int) $data['sub_category_id'];
            $this->categoryScopeService->assertAllowsProjectSubCategory($request->user(), FinanceContext::project($project), $localCategoryId, 'sub_category_id');
            app(BudgetCategoryGuard::class)->assertAssignable($localCategoryId, null, 'sub_category_id');
            $periodStart = Carbon::parse($data['period_start'])->startOfMonth()->toDateString();
            $scopeKey = Budget::scopeKeyFor($project->id, $localCategoryId);
            $budget = Budget::withTrashed()
                ->where('finance_scope_id', $project->finance_scope_id)
                ->forPeriodMonth($periodStart)
                ->where('sub_category_id', $localCategoryId)
                ->lockForUpdate()->first();

            if ($budget && ! $budget->trashed()) {
                throw ValidationException::withMessages([
                    'category' => __('validation.unique', ['attribute' => 'category']),
                ]);
            }

            if (! $budget) {
                $budget = new Budget([
                    'finance_scope_id' => $project->finance_scope_id,
                    'created_by_user_id' => $request->user()->id,
                    'period_start' => $periodStart,
                    'scope_key' => $scopeKey,
                ]);
            } else {
                $periodStart = $budget->period_start->toDateString();
            }
            if ($budget->trashed()) {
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
            ])->chooseDateResolutions($data['date_resolutions'] ?? [])->save();

            return back()->with('success', __('lang.budget_created'));
        }, attempts: 3);
    }

    public function update(Request $request, Project $project, Budget $budget): RedirectResponse
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $project, $budget): RedirectResponse {
            [$project] = app(\App\Services\Projects\ProjectScopeWriteLock::class)->acquire($project, false);
            $budget = Budget::query()->where('finance_scope_id', $project->finance_scope_id)->lockForUpdate()->findOrFail($budget->id);
            $this->authorizeProjectBudget($request, $project, $budget);
            app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $project->finance_scope_id, $request->input('scope_settings_version'));

            $data = $this->validatedData($request);
            $localCategoryId = (int) $data['sub_category_id'];
            $this->categoryScopeService->includingArchived()->assertAllowsProjectSubCategory($request->user(), FinanceContext::project($project), $localCategoryId, 'sub_category_id');
            app(BudgetCategoryGuard::class)->assertAssignable($localCategoryId, $budget->sub_category_id, 'sub_category_id');
            $periodStart = $budget->periodStartForEdit($data['period_start']);
            $scopeKey = Budget::scopeKeyFor($project->id, $localCategoryId);
            $duplicate = Budget::withTrashed()
                ->where('finance_scope_id', $project->finance_scope_id)
                ->whereKeyNot($budget->id)
                ->forPeriodMonth($periodStart)
                ->where('sub_category_id', $localCategoryId)
                ->exists();

            if ($duplicate) {
                throw ValidationException::withMessages([
                    'category' => __('validation.unique', ['attribute' => 'category']),
                ]);
            }

            $budget->chooseDateResolutions($data['date_resolutions'] ?? [])->update([
                'sub_category_id' => $localCategoryId,
                'scope_key' => $scopeKey,
                'period_start' => $periodStart,
                'amount' => $data['amount'],
                'currency_snapshot' => app(BudgetProgress::class)->currencyForWrite($budget, $data['currency_snapshot'] ?? null, $data['amount']),
                'is_active' => $data['is_active'] ?? true,
            ]);

            return back()->with('success', __('lang.budget_updated'));
        }, attempts: 3);
    }

    public function destroy(Request $request, Project $project, Budget $budget): RedirectResponse
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $project, $budget): RedirectResponse {
            [$project] = app(\App\Services\Projects\ProjectScopeWriteLock::class)->acquire($project, false);
            $budget = Budget::query()->where('finance_scope_id', $project->finance_scope_id)->lockForUpdate()->findOrFail($budget->id);
            $this->authorizeProjectBudget($request, $project, $budget);
            $budget->delete();

            return back()->with('success', __('lang.budget_deleted'));
        }, attempts: 3);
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
            'date_resolutions' => ['sometimes', 'array:period_start'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399'],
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
