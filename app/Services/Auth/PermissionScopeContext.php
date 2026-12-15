<?php

namespace App\Services\Auth;

use App\Contracts\Auth\PermissionProvider;
use App\Models\FinanceScope;
use Closure;

final class PermissionScopeContext
{
    public function __construct(private readonly PermissionProvider $permissionProvider) {}

    public function runSystem(Closure $callback): mixed
    {
        return $this->permissionProvider->runInSystem($callback);
    }

    public function runForScope(FinanceScope|int $scope, Closure $callback): mixed
    {
        return $this->permissionProvider->runInScope($scope, $callback);
    }

    public function setSystem(): void
    {
        $this->permissionProvider->setSystem();
    }
}
