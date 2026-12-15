<?php

namespace App\Services\Scopes;

use App\Contracts\Auth\PermissionProvider;
use App\Contracts\Scopes\ScopeAccessResolver;
use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final class ConfiguredScopeAccessResolver implements ScopeAccessResolver
{
    public function __construct(private readonly PermissionProvider $permissions) {}

    public function canAccess(User $user, FinanceScope $scope): bool
    {
        if ($this->scopeType($scope) === FinanceScopeType::Personal->value) {
            return (int) $scope->owner_user_id === (int) $user->id;
        }

        if ($this->scopeType($scope) === FinanceScopeType::Team->value) {
            return $this->hasActiveMembership($user, (int) $scope->id);
        }

        if ($this->scopeType($scope) === FinanceScopeType::Project->value) {
            return $this->hasActiveMembership($user, (int) $scope->id)
                && $this->permissions->hasRoleAssignment($user, $scope);
        }

        if ($this->permissions->hasRoleAssignment($user, $scope)) {
            return true;
        }

        return $this->hasSystemBypass($user, $scope);
    }

    /**
     * @return Collection<int, FinanceScope>
     */
    public function accessibleScopes(User $user, ?string $type = null): Collection
    {
        $query = FinanceScope::query();

        if ($type) {
            $query->where('type', $type);
        }

        if ($type === FinanceScopeType::Personal->value) {
            return $query
                ->where('owner_user_id', $user->id)
                ->orderBy('name')
                ->get();
        }

        if ($type === FinanceScopeType::Team->value) {
            $scopeIds = DB::table('finance_scope_members')
                ->where('user_id', $user->id)
                ->where('status', 'active')
                ->pluck('finance_scope_id');

            return $query
                ->whereIn('id', $scopeIds)
                ->orderBy('name')
                ->get();
        }

        if ($type === FinanceScopeType::Organization->value && $this->hasSystemPermission($user, 'projects.view')) {
            return $query
                ->orderBy('name')
                ->get();
        }

        $scopeIds = $this->permissions->scopeIdsForUser($user);

        $activeProjectScopeIds = DB::table('finance_scope_members')
            ->where('user_id', $user->id)->where('status', 'active')->pluck('finance_scope_id');

        $query->where(function ($query) use ($activeProjectScopeIds): void {
            $query->where('type', '!=', FinanceScopeType::Project->value)
                ->orWhereIn('id', $activeProjectScopeIds);
        });

        return $query
            ->whereIn('id', $scopeIds)
            ->orderBy('name')
            ->get();
    }

    private function hasActiveMembership(User $user, int $scopeId): bool
    {
        return DB::table('finance_scope_members')
            ->where('finance_scope_id', $scopeId)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->exists();
    }

    private function hasSystemBypass(User $user, FinanceScope $scope): bool
    {
        return match ($this->scopeType($scope)) {
            FinanceScopeType::Organization->value => $this->hasSystemPermission($user, 'projects.view'),
            default => false,
        };
    }

    private function hasSystemPermission(User $user, string $permission): bool
    {
        return $this->permissions->canInSystem($user, $permission);
    }

    private function scopeType(FinanceScope $scope): string
    {
        return $scope->type instanceof FinanceScopeType ? $scope->type->value : (string) $scope->type;
    }
}
