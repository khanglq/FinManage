<?php

namespace App\Http\Controllers\Personal\Concerns;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\Goal;
use App\Models\SubCategory;
use App\Models\Transaction;
use Illuminate\Http\Request;

trait ResolvesPersonalFinanceScope
{
    private function personalScope(Request $request): FinanceScope
    {
        $scope = $request->attributes->get('personalFinanceScope')
            ?? $request->attributes->get('financeScope');

        abort_unless($scope instanceof FinanceScope, 404);

        return $scope;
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
