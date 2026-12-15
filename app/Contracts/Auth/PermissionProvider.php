<?php

namespace App\Contracts\Auth;

use App\Models\FinanceScope;
use App\Models\User;
use Closure;

interface PermissionProvider
{
    public function canInScope(User $user, FinanceScope $scope, string $permission): bool;

    public function canInSystem(User $user, string $permission): bool;

    public function runInScope(FinanceScope|int $scope, Closure $callback): mixed;

    public function runInSystem(Closure $callback): mixed;

    public function setSystem(): void;

    public function assignRole(User $user, FinanceScope $scope, int $roleId): void;

    public function replaceRole(User $user, FinanceScope $scope, int $roleId): void;

    public function removeRoles(User $user, FinanceScope $scope): void;

    public function hasRoleAssignment(User $user, FinanceScope $scope): bool;

    /**
     * @return list<int>
     */
    public function scopeIdsForUser(User $user): array;

    /**
     * @return list<int>
     */
    public function userIdsForScope(FinanceScope $scope): array;

    /**
     * @return list<int>
     */
    public function userIdsForSystem(): array;

    /**
     * @return list<int>
     */
    public function roleIdsForUserInScope(User $user, FinanceScope $scope): array;

    /**
     * @return list<int>
     */
    public function roleIdsForUserInSystem(User $user): array;
}
