<?php

namespace App\Http\Controllers\Personal;

use App\Enums\TransactionType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Personal\Concerns\ResolvesPersonalFinanceScope;
use App\Models\Budget;
use App\Models\FinanceScope;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Services\Finance\BudgetProgress;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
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
        return $this->personalReadSnapshot($request, fn (FinanceScope $scope): Response => $this->listing($scope));
    }

    private function listing(FinanceScope $scope): Response
    {
        return Inertia::render('Personal/Budgets', [
            'scope' => ['id' => $scope->id, 'type' => $scope->type->value],
            'budgets' => $this->budgetRows($scope),
            'sub_categories' => $this->expenseSubCategories($scope->id),
        ]);
    }

    public function report(Request $request): Response
    {
        return $this->personalReadSnapshot($request, function (FinanceScope $scope) use ($request): Response {
            $filters = $request->validate(['period' => ['nullable', 'date_format:Y-m']]);
            return Inertia::render('Personal/BudgetReport', [
                'filters' => $filters, 'rows' => $this->budgetRows($scope, $filters['period'] ?? null),
                'report_path' => '/personal/finance/reports/budgets', 'hub_path' => '/personal/finance/reports/hub',
                'budgets_path' => '/personal/finance/budgets',
            ]);
        });
    }

    public function reportExport(Request $request): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $rows = $this->personalReadSnapshot($request, function (FinanceScope $scope) use ($request): array {
            $filters = $request->validate(['period' => ['nullable', 'date_format:Y-m']]);
            return $this->budgetRows($scope, $filters['period'] ?? null)->all();
        });
        return response()->streamDownload(function () use ($request, $rows): void {
            $this->personalExportStream($request, function () use ($rows): void {
                $safe = static function (?string $value): string { $value ??= ''; return preg_match('/^[\s\x00-\x1f]*[=+@\-]/u', $value) ? "'".$value : $value; };
                $out = fopen('php://output', 'wb');
                fputcsv($out, [__('lang.month'), __('lang.category'), __('lang.sub_category'), __('lang.status'), __('lang.budget_amount'), __('lang.currency'), __('lang.used'), __('lang.remaining'), __('lang.budget_over_amount'), __('lang.budget_report_issue')], escape: '');
                foreach ($rows as $row) {
                    fputcsv($out, [substr($row['period_start'], 0, 7), $safe($row['sub_category']?->category?->name), $safe($row['sub_category']?->name), $row['is_active'] ? __('lang.status_active') : __('lang.status_inactive'),
                        $row['amount'], $row['currency'] ?? 'UNKNOWN', $row['used'] ?? '', $row['remaining'] ?? '', $row['over_budget'] ?? '',
                        match ($row['progress_issue']) { 'missing_snapshot' => __('lang.budget_resolve_snapshot'), 'currency_mismatch' => __('lang.budget_resolve_mismatch'), 'budget_currency_missing' => __('lang.budget_resolve_currency'), default => '' }], escape: '');
                }
                fclose($out);
            });
        }, 'personal-budget-report.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function budgetRows(FinanceScope $scope, ?string $period = null): Collection
    {
        $startPeriod = $period ? Carbon::createFromFormat('!Y-m', $period)->startOfMonth() : null;
        return Budget::query()
            ->forFinanceScope($scope)
            ->when($startPeriod, fn ($query, Carbon $start) => $query->whereDate('period_start', '>=', $start->toDateString())
                ->whereDate('period_start', '<=', $start->copy()->endOfMonth()->toDateString()))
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

                $progress = app(BudgetProgress::class)->calculate($budget, $used);
                $over = $progress['used'] === null ? null : BigDecimal::of($progress['used'])->minus($budget->amount);
                if ($over?->isNegative()) $over = BigDecimal::zero();
                return [
                    'id' => $budget->id,
                    'sub_category_id' => $budget->sub_category_id,
                    'sub_category' => $budget->subCategory,
                    'period_start' => $budget->period_start->toDateString(),
                    'amount' => $budget->amount,
                    'is_active' => $budget->is_active,
                    ...$progress, 'over_budget' => $over === null ? null : (string) $over->toScale(3),
                ];
            });
    }

    public function store(Request $request): RedirectResponse
    {
        $scope = $this->personalScope($request);
        return app(\App\Services\Scopes\ScopeWriteFence::class)->run([(int) $scope->id], function () use ($request, $scope): RedirectResponse {
            app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $scope->id, $request->input('scope_settings_version'));
            $data = $this->validatedData($request, $scope->id);
            $this->assertBudgetSubCategory($scope->id, (int) $data['sub_category_id']);
            $periodStart = Carbon::parse($data['period_start'])->startOfMonth()->toDateString();
            $scopeKey = Budget::scopeKeyFor(null, (int) $data['sub_category_id']);
            $matches = Budget::withTrashed()
                ->where('finance_scope_id', $scope->id)
                ->forPeriodMonth($periodStart)
                ->where('sub_category_id', (int) $data['sub_category_id'])
                ->lockForUpdate()->limit(2)->get();
            if ($matches->count() > 1) {
                throw ValidationException::withMessages(['sub_category_id' => __('validation.unique', ['attribute' => 'sub category'])]);
            }
            $budget = $matches->first();

            if (! $budget) {
                $budget = new Budget([
                    'finance_scope_id' => $scope->id,
                    'period_start' => $periodStart,
                    'scope_key' => $scopeKey,
                ]);
                $budget->created_by_user_id = $request->user()->id;
            } else {
                $periodStart = $budget->period_start->toDateString();
            }
            if ($budget->trashed()) {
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
            ])->chooseDateResolutions($data['date_resolutions'] ?? [])->save();

            return back()->with('success', __('lang.budget_created'));
        }, didWrite: static fn (): bool => false);
    }

    public function update(Request $request, Budget $budget): RedirectResponse
    {
        $scope = $this->personalScope($request);
        return app(\App\Services\Scopes\ScopeWriteFence::class)->run([(int) $scope->id], function () use ($request, $budget, $scope): RedirectResponse {
            app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $scope->id, $request->input('scope_settings_version'));
            $budget = Budget::query()->where('finance_scope_id', $scope->id)->lockForUpdate()->findOrFail($budget->id);
            $budget = $this->personalBudget($request, $budget);
            $data = $this->validatedData($request, $scope->id);
            $this->assertBudgetSubCategory($scope->id, (int) $data['sub_category_id'], $budget);
            $periodStart = $budget->periodStartForEdit($data['period_start']);
            $scopeKey = Budget::scopeKeyFor(null, (int) $data['sub_category_id']);
            $duplicate = Budget::withTrashed()
                ->where('finance_scope_id', $scope->id)
                ->whereKeyNot($budget->id)
                ->forPeriodMonth($periodStart)
                ->where('sub_category_id', (int) $data['sub_category_id'])
                ->exists();

            if ($duplicate) {
                throw ValidationException::withMessages([
                    'sub_category_id' => __('validation.unique', ['attribute' => 'sub category']),
                ]);
            }

            $budget->chooseDateResolutions($data['date_resolutions'] ?? [])->update([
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
        }, didWrite: static fn (): bool => false);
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
            'date_resolutions' => ['sometimes', 'array:period_start'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'currency_snapshot' => ['nullable', 'string', 'in:VND,USD'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }
}
