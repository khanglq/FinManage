<?php

namespace App\Http\Controllers\Organizations;

use App\Enums\FinanceScopeType;
use App\Http\Controllers\Controller;
use App\Models\FinanceScope;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Services\Reports\TransactionCategoryOverrideService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class TransactionCategoryOverrideController extends Controller
{
    public function __construct(
        private readonly TransactionCategoryOverrideService $transactionCategoryOverrideService,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $organization = $this->resolveOrganization($request);
        $data = $request->validate([
            'transaction_id' => ['required', 'integer', 'exists:transactions,id'],
            'target_sub_category_id' => ['required', 'integer', 'exists:sub_categories,id'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->transactionCategoryOverrideService->setOverride(
            Transaction::query()->findOrFail($data['transaction_id']),
            $organization,
            SubCategory::query()->findOrFail($data['target_sub_category_id']),
            $request->user(),
            $data['reason'] ?? null,
        );

        return back()->with('success', __('lang.transaction_category_override_saved'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $parameter = $request->route('transaction');
        $transaction = $parameter instanceof Transaction ? $parameter : Transaction::query()->findOrFail($parameter);
        $organization = $this->resolveOrganization($request);

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        $this->transactionCategoryOverrideService->clearOverride($transaction, $organization, $request->user(), $data['reason'] ?? null);

        return back()->with('success', __('lang.transaction_category_override_cleared'));
    }

    private function resolveOrganization(Request $request): FinanceScope
    {
        $organization = $request->route('organization');

        abort_unless($organization instanceof FinanceScope && $organization->type === FinanceScopeType::Organization, 404);

        return $organization;
    }
}
