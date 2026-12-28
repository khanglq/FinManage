<?php

namespace App\Http\Controllers\Personal\Concerns;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\Goal;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

trait ResolvesPersonalFinanceScope
{
    private function personalScope(Request $request): FinanceScope
    {
        $scope = $request->attributes->get('personalFinanceScope')
            ?? $request->attributes->get('financeScope');

        abort_unless($scope instanceof FinanceScope, 404);

        return $scope;
    }

    private function personalReadSnapshot(Request $request, callable $read, ?callable $visibleLinkedScopeIds = null): mixed
    {
        $scopeId = (int) $this->personalScope($request)->id;
        return DB::transaction(function () use ($scopeId, $request, $read, $visibleLinkedScopeIds): mixed {
            $scope = FinanceScope::query()->whereKey($scopeId)
                ->where('owner_user_id', $request->user()->id)->firstOrFail();
            abort_if($scope->active_change_id !== null, 409, __('lang.scope_change_in_progress'));
            if ($visibleLinkedScopeIds !== null) {
                $ids = $visibleLinkedScopeIds();
                abort_if(FinanceScope::query()->whereIn('id', $ids)->whereNotNull('active_change_id')->exists(),
                    409, __('lang.scope_change_in_progress'));
            }
            $this->syncPersonalReadContext($scope);

            return $read($scope);
        });
    }

    /** Recheck ownership and active account at download time while retaining the captured data snapshot. */
    private function personalExportStream(Request $request, callable $write): void
    {
        $scopeId = (int) $this->personalScope($request)->id;
        $actorId = (int) $request->user()->id;
        DB::transaction(function () use ($scopeId, $actorId, $write): void {
            $scope = FinanceScope::query()->whereKey($scopeId)->lockForUpdate()->first();
            $actor = User::query()->whereKey($actorId)->where('status', 'active')->lockForUpdate()->first();
            abort_unless($actor && $scope && (int) $scope->owner_user_id === $actorId, 403);
            $write();
        });
    }

    /** Align the shared display zone with the snapshot used by a guarded reader. */
    private function syncPersonalReadContext(FinanceScope $scope): void
    {
        $active = Inertia::getShared('activeScope');
        if (! is_array($active) || ($active['kind'] ?? null) !== 'personal'
            || (int) ($active['id'] ?? 0) !== (int) $scope->id) return;
        try {
            $today = app(\App\Services\Scopes\BusinessClock::class)->today($scope->business_timezone);
        } catch (\InvalidArgumentException) {
            $today = null;
        }
        $active['businessTimezone'] = $scope->business_timezone;
        $active['settingsVersion'] = (int) $scope->settings_version;
        $active['businessToday'] = $today;
        Inertia::share('activeScope', $active);
        $available = Inertia::getShared('availableScopes');
        if (is_array($available) && is_array($available['active'] ?? null)
            && ($available['active']['kind'] ?? null) === 'personal'
            && (int) ($available['active']['id'] ?? 0) === (int) $scope->id) {
            $available['active'] = $active;
            Inertia::share('availableScopes', $available);
        }
    }

    private function personalAccount(Request $request, Account $account): Account
    {
        abort_unless((int) $account->finance_scope_id === (int) $this->personalScope($request)->id, 404);

        return $account;
    }

    private function personalCategory(Request $request, Category $category): Category
    {
        abort_unless((int) $category->finance_scope_id === (int) $this->personalScope($request)->id, 404);

        return $category;
    }

    private function personalSubCategory(Request $request, SubCategory $subCategory): SubCategory
    {
        abort_unless((int) $subCategory->finance_scope_id === (int) $this->personalScope($request)->id, 404);

        return $subCategory;
    }

    private function personalTransaction(Request $request, Transaction $transaction): Transaction
    {
        abort_unless((int) $transaction->finance_scope_id === (int) $this->personalScope($request)->id, 404);

        return $transaction;
    }

    private function personalBudget(Request $request, Budget $budget): Budget
    {
        abort_unless((int) $budget->finance_scope_id === (int) $this->personalScope($request)->id, 404);

        return $budget;
    }

    private function personalGoal(Request $request, Goal $goal): Goal
    {
        abort_unless((int) $goal->finance_scope_id === (int) $this->personalScope($request)->id, 404);

        return $goal;
    }
}
