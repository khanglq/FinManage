<?php

namespace App\Services\Reports;

use App\Models\FinanceScope;
use App\Enums\FinanceScopeType;
use App\Enums\TransactionType;
use App\Models\SubCategory;
use App\Models\Transaction;
use Illuminate\Validation\ValidationException;

final class ReportingScopeValidator
{
    public function assertSourceSubCategoryCanRollUp(
        SubCategory $source,
        FinanceScope $targetScope,
    ): void {
        $sourceScope = $source->financeScope;

        if (! $sourceScope || $sourceScope->type !== FinanceScopeType::Project
            || $targetScope->type !== FinanceScopeType::Organization
            || (int) $sourceScope->parent_scope_id !== (int) $targetScope->id) {
            throw ValidationException::withMessages([
                'source_sub_category_id' => __('lang.category_mapping_source_invalid'),
            ]);
        }
        $this->assertActiveLeaf($source, 'source_sub_category_id');
    }

    public function assertTransactionCanRollUp(
        Transaction $transaction,
        FinanceScope $targetScope,
    ): void {
        $ownerScope = $transaction->financeScope;

        if (! $ownerScope || (int) $ownerScope->parent_scope_id !== (int) $targetScope->id) {
            throw ValidationException::withMessages([
                'transaction_id' => __('lang.transaction_override_source_invalid'),
            ]);
        }
    }

    public function assertTargetSubCategoryBelongsToScope(
        SubCategory $target,
        FinanceScope $targetScope,
    ): void {
        if ((int) $target->finance_scope_id !== (int) $targetScope->id) {
            throw ValidationException::withMessages([
                'target_sub_category_id' => __('lang.category_mapping_target_invalid'),
            ]);
        }
        $this->assertActiveLeaf($target, 'target_sub_category_id');
    }

    public function assertSameCategoryDirection(SubCategory $source, SubCategory $target): void
    {
        if (! $source->category || ! $target->category || $source->category->type !== $target->category->type) {
            throw ValidationException::withMessages(['target_sub_category_id' => __('lang.category_mapping_direction_invalid')]);
        }
    }

    public function assertTransactionDirection(Transaction $transaction, SubCategory $target): void
    {
        $direction = TransactionType::tryFrom($transaction->type)?->settledType()->value;
        if (! $direction || ! $target->category || $target->category->type !== $direction) {
            throw ValidationException::withMessages(['target_sub_category_id' => __('lang.category_mapping_direction_invalid')]);
        }
    }

    private function assertActiveLeaf(SubCategory $node, string $field): void
    {
        $category = $node->category;
        if ($node->trashed() || ! $node->is_active || ! $category || $category->trashed() || ! $category->is_active
            || (int) $category->finance_scope_id !== (int) $node->finance_scope_id || $node->children()->exists()
            || $node->ancestors()->withTrashed()->where(fn ($query) => $query->where('is_active', false)->orWhereNotNull('deleted_at'))->exists()) {
            throw ValidationException::withMessages([$field => __('lang.category_mapping_leaf_invalid')]);
        }
    }
}
