<?php

namespace App\Services\Receipts;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use Illuminate\Support\Facades\Schema;

final class ReceiptStagingFeature
{
    public function enabled(int $scopeId): bool
    {
        return FinanceScope::query()->whereKey($scopeId)->whereIn('type', [
            FinanceScopeType::Personal->value,
            FinanceScopeType::Team->value,
            FinanceScopeType::Project->value,
            FinanceScopeType::Organization->value,
        ])->exists();
    }

    public function assertAvailable(): void
    {
        abort_unless(Schema::hasTable('receipt_objects'), 503, __('lang.receipt_service_not_ready'));
    }
}
