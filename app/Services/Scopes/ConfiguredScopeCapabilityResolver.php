<?php

namespace App\Services\Scopes;

use App\Contracts\Scopes\ScopeCapabilityResolver;
use App\Enums\ScopeCapability;
use App\Models\FinanceScope;
use Illuminate\Validation\ValidationException;

final class ConfiguredScopeCapabilityResolver implements ScopeCapabilityResolver
{
    public function supports(FinanceScope $scope, ScopeCapability $capability): bool
    {
        $type = $this->scopeType($scope);
        $capabilities = config("finance_scope_capabilities.{$type}", []);

        return in_array($capability->value, $capabilities, true);
    }

    public function assertSupports(FinanceScope $scope, ScopeCapability $capability): void
    {
        if ($this->supports($scope, $capability)) {
            return;
        }

        throw ValidationException::withMessages([
            'scope' => __('lang.finance_scope_capability_unsupported'),
        ]);
    }

    private function scopeType(FinanceScope $scope): string
    {
        $type = $scope->getRawOriginal('type') ?? $scope->getAttribute('type');

        if ($type instanceof \BackedEnum) {
            return (string) $type->value;
        }

        return (string) $type;
    }
}
