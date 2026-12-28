<?php

namespace App\Services\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use LogicException;

/** Select the existing conversion implementation for the scope being fenced. */
final class ScopedCurrencyChangeEngine implements CurrencyChangeEngine
{
    public function ready(): bool
    {
        return true;
    }

    public function forScope(FinanceScope $scope): CurrencyChangeEngine
    {
        return match ($scope->type) {
            FinanceScopeType::Personal => app(PersonalObligationCurrencyChangeEngine::class),
            FinanceScopeType::Team => app(TeamSettlementCurrencyChangeEngine::class),
            FinanceScopeType::Organization, FinanceScopeType::Project => app(StandaloneCurrencyChangeEngine::class),
            default => throw new LogicException('Unsupported currency scope.'),
        };
    }

    public function apply(FinanceScope $scope, array $preview, int $runId): void
    {
        $this->forScope($scope)->apply($scope, $preview, $runId);
    }
}
