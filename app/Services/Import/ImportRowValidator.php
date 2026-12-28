<?php

namespace App\Services\Import;

use App\Enums\FinanceScopeType;
use App\Finance\FinanceContext;
use App\Http\Requests\Projects\StoreProjectTransactionRequest;
use App\Http\Requests\Transactions\StoreTransactionRequest;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\MoneyAmountPrecision;
use App\Services\Scopes\LocalDateAnchor;
use App\Services\Scopes\ScopeDateError;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class ImportRowValidator
{
    /** @param array<string, string|null> $data @return array<string, mixed> */
    public function validate(User $actor, ?Project $project, array $data, ?FinanceScope $organization = null): array
    {
        abort_unless(($project === null) !== ($organization === null), 404);
        abort_if($organization !== null && $organization->type !== FinanceScopeType::Organization, 404);
        foreach (['sub_category_id', 'global_sub_category_id', 'project_sub_category_id', 'transaction_date', 'due_date', 'reference', 'description'] as $field) {
            if (($data[$field] ?? null) === '') {
                $data[$field] = null;
            }
        }
        $rules = $project ? StoreProjectTransactionRequest::transactionRules() : StoreTransactionRequest::transactionRules();
        $data = Validator::make($data, $rules)->validate();
        if (in_array($data['type'], ['upcoming_income', 'upcoming_expense'], true)) {
            $data['transaction_date'] = null;
        }
        $scope = $project ? FinanceContext::project($project) : FinanceContext::organization($organization);
        $timezone = (string) FinanceScope::query()->whereKey($scope->financeScopeId())->value('business_timezone');
        foreach (['transaction_date', 'due_date'] as $dateField) {
            if (empty($data[$dateField])) continue;
            try {
                LocalDateAnchor::fromUserDate((string) $data[$dateField], $timezone);
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages([$dateField => ScopeDateError::message((string) $data[$dateField], $timezone)]);
            }
        }
        $account = Account::query()->where('finance_scope_id', $scope->financeScopeId())
            ->where('is_active', true)->whereKey($data['account_id'])->first();
        if (! $account || ! $account->currency || ($project && (int) $account->project_id !== (int) $project->id)) {
            throw ValidationException::withMessages(['account_id' => __('validation.exists', ['attribute' => 'account_id'])]);
        }

        $scopeCurrency = FinanceScope::query()->whereKey($scope->financeScopeId())->value('currency_code');
        if ($scopeCurrency === null || $scopeCurrency !== strtoupper(trim((string) $account->currency))) {
            throw ValidationException::withMessages(['account_id' => __('lang.transaction_currency_mismatch')]);
        }

        $field = 'sub_category_id';
        $id = $data[$field] ?? null;
        if (! $id) {
            throw ValidationException::withMessages([$field => __('lang.project_local_category_required')]);
        }
        $categoryScope = app(CategoryScopeService::class);
        if ($project) {
            $categoryScope->assertAllowsProjectSubCategory($actor, $scope, (int) $id, $field);
        } else {
            $categoryScope->assertAllowsSubCategory($actor, (int) $id, $scope, $field);
        }
        $type = str_contains((string) $data['type'], 'income') ? 'income' : 'expense';
        $leaf = SubCategory::query()->with('category')->where('is_active', true)->find($id);
        if (! $leaf || ! $leaf->category || ! $leaf->category->is_active || $leaf->category->type !== $type
            || $leaf->children()->exists() || $leaf->ancestors()->withTrashed()
                ->where(fn ($query) => $query->where('is_active', false)->orWhereNotNull('deleted_at'))->exists()) {
            throw ValidationException::withMessages([$field => __('lang.sub_category_out_of_scope')]);
        }
        app(MoneyAmountPrecision::class)->assertAllowed($data['amount'], $account->currency);
        $data['expected_account_currency'] = strtoupper((string) $account->currency);

        return $data;
    }
}
