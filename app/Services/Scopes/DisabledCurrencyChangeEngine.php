<?php

namespace App\Services\Scopes;

use App\Models\FinanceScope;
use LogicException;

final class DisabledCurrencyChangeEngine implements CurrencyChangeEngine
{
    public function ready(): bool
    {
        return false;
    }

    public function apply(FinanceScope $scope, array $preview, int $runId): void
    {
        throw new LogicException('Currency conversion is not available yet.');
    }
}
