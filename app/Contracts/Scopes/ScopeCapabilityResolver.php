<?php

namespace App\Contracts\Scopes;

use App\Enums\ScopeCapability;
use App\Models\FinanceScope;

interface ScopeCapabilityResolver
{
    public function supports(FinanceScope $scope, ScopeCapability $capability): bool;

    public function assertSupports(FinanceScope $scope, ScopeCapability $capability): void;
}
