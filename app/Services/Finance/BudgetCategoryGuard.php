<?php

namespace App\Services\Finance;

use App\Models\SubCategory;
use Illuminate\Validation\ValidationException;

class BudgetCategoryGuard
{
    public function assertAssignable(?int $id, ?int $existingId, string $field): void
    {
        if ($id === null || $id === $existingId) {
            return;
        }

        $assignable = SubCategory::query()->whereKey($id)->where('is_active', true)
            ->whereHas('category', fn ($query) => $query->whereNull('deleted_at')->where('is_active', true)->where('type', 'expense'))
            ->exists();

        if (! $assignable) {
            throw ValidationException::withMessages([$field => __('lang.sub_category_out_of_scope')]);
        }
    }
}
