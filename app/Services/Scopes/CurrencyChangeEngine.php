<?php

namespace App\Services\Scopes;

use App\Models\FinanceScope;

/** Internal worker called only while the publisher holds all related scope locks. */
interface CurrencyChangeEngine
{
    public function ready(): bool;

    /** Apply all monetary rows and their audit items within the current transaction. */
    public function apply(FinanceScope $scope, array $preview, int $runId): void;
}
