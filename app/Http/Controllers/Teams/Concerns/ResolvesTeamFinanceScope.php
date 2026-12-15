<?php

namespace App\Http\Controllers\Teams\Concerns;

use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\SubCategory;
use App\Models\Transaction;
use Illuminate\Http\Request;

trait ResolvesTeamFinanceScope
{
    private function teamScope(Request $request): FinanceScope
    {
        $team = $request->attributes->get('team') ?? $request->route('team');

        abort_unless($team instanceof FinanceScope, 404);

        return $team;
    }

    private function teamAccount(Request $request, Account $account): Account
    {
        abort_unless((int) $account->finance_scope_id === (int) $this->teamScope($request)->id, 404);

        return $account;
    }

    private function teamCategory(Request $request, Category $category): Category
    {
        abort_unless((int) $category->finance_scope_id === (int) $this->teamScope($request)->id, 404);

        return $category;
    }

    private function teamSubCategory(Request $request, SubCategory $subCategory): SubCategory
    {
        abort_unless((int) $subCategory->finance_scope_id === (int) $this->teamScope($request)->id, 404);

        return $subCategory;
    }

    private function teamTransaction(Request $request, Transaction $transaction): Transaction
    {
        abort_unless((int) $transaction->finance_scope_id === (int) $this->teamScope($request)->id, 404);

        return $transaction;
    }
}
