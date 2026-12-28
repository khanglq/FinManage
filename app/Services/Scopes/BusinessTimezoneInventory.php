<?php

namespace App\Services\Scopes;

use App\Models\FinanceScope;

/** Read-only inventory; no historical timezone is inferred from configuration. */
final class BusinessTimezoneInventory
{
    /** @return list<array{scope_id: int, type: string, reason: string}> */
    public function exceptions(): array
    {
        $result = [];
        $validator = app(BusinessTimezone::class);
        foreach (FinanceScope::withTrashed()->orderBy('id')->cursor() as $scope) {
            $value = $scope->business_timezone;
            if ($value === null || $value === '') {
                $reason = 'missing';
            } elseif (! $validator->valid($value)) {
                $reason = 'invalid';
            } else {
                continue;
            }
            $result[] = ['scope_id' => (int) $scope->id, 'type' => $scope->type->value, 'reason' => $reason];
        }

        return $result;
    }
}
