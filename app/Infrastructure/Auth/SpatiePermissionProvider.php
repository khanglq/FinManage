<?php

namespace App\Infrastructure\Auth;

use App\Contracts\Auth\PermissionProvider;
use App\Models\FinanceScope;
use App\Models\Role;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

use function getPermissionsTeamId;

final class SpatiePermissionProvider implements PermissionProvider
{
    public function __construct(private readonly PermissionRegistrar $permissionRegistrar) {}

    public function canInScope(User $user, FinanceScope $scope, string $permission): bool
    {
        return $this->runInScope($scope, function () use ($user, $permission): bool {
            $snapshot = clone $user;
            $snapshot->unsetRelation('roles');
            $snapshot->unsetRelation('permissions');

            return $snapshot->can($permission);
        });
    }

    public function canInSystem(User $user, string $permission): bool
    {
        return $this->runInSystem(function () use ($user, $permission): bool {
            $snapshot = clone $user;
            $snapshot->unsetRelation('roles');
            $snapshot->unsetRelation('permissions');

            return $snapshot->can($permission);
        });
    }

    public function runInScope(FinanceScope|int $scope, Closure $callback): mixed
    {
        return $this->runWithTeamId($scope instanceof FinanceScope ? (int) $scope->id : (int) $scope, $callback);
    }

    public function runInSystem(Closure $callback): mixed
    {
        return $this->runWithTeamId(0, $callback);
    }

    public function setSystem(): void
    {
        $this->permissionRegistrar->setPermissionsTeamId(0);
    }

    public function assignRole(User $user, FinanceScope $scope, int $roleId): void
    {
        $role = $this->roleForScope($scope, $roleId);

        DB::transaction(function () use ($user, $scope, $role): void {
            $this->insertAssignment($user, $scope, $role);
        });

        $this->forgetAssignments($user);
    }

    public function replaceRole(User $user, FinanceScope $scope, int $roleId): void
    {
        $role = $this->roleForScope($scope, $roleId);

        DB::transaction(function () use ($user, $scope, $role): void {
            $this->deleteAssignments($user, $scope);
            $this->insertAssignment($user, $scope, $role);
        });

        $this->forgetAssignments($user);
    }

    public function removeRoles(User $user, FinanceScope $scope): void
    {
        DB::transaction(function () use ($user, $scope): void {
            $this->deleteAssignments($user, $scope);
        });

        $this->forgetAssignments($user);
    }

    public function hasRoleAssignment(User $user, FinanceScope $scope): bool
    {
        return DB::table('model_has_roles')
            ->where('model_type', $user->getMorphClass())
            ->where('model_id', $user->id)
            ->where('finance_scope_id', $scope->id)
            ->exists();
    }

    public function scopeIdsForUser(User $user): array
    {
        return DB::table('model_has_roles')
            ->where('model_type', $user->getMorphClass())
            ->where('model_id', $user->id)
            ->where('finance_scope_id', '>', 0)
            ->pluck('finance_scope_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    public function userIdsForScope(FinanceScope $scope): array
    {
        return DB::table('model_has_roles')
            ->where('model_type', (new User)->getMorphClass())
            ->where('finance_scope_id', $scope->id)
            ->pluck('model_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    public function userIdsForSystem(): array
    {
        return DB::table('model_has_roles')
            ->where('model_type', (new User)->getMorphClass())
            ->where('finance_scope_id', 0)
            ->pluck('model_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    public function roleIdsForUserInScope(User $user, FinanceScope $scope): array
    {
        return DB::table('model_has_roles')
            ->where('model_type', $user->getMorphClass())
            ->where('model_id', $user->id)
            ->where('finance_scope_id', $scope->id)
            ->pluck('role_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    public function roleIdsForUserInSystem(User $user): array
    {
        return DB::table('model_has_roles')
            ->where('model_type', $user->getMorphClass())
            ->where('model_id', $user->id)
            ->where('finance_scope_id', 0)
            ->pluck('role_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    private function runWithTeamId(int $teamId, Closure $callback): mixed
    {
        $previous = (int) (getPermissionsTeamId() ?? 0);
        $this->permissionRegistrar->setPermissionsTeamId($teamId);

        try {
            return $callback();
        } finally {
            $this->permissionRegistrar->setPermissionsTeamId($previous);
        }
    }

    private function roleForScope(FinanceScope $scope, int $roleId): Role
    {
        $role = Role::query()->findOrFail($roleId);

        if ((int) ($role->finance_scope_id ?? 0) !== (int) $scope->id) {
            throw ValidationException::withMessages([
                'role_id' => __('lang.role_scope_mismatch'),
            ]);
        }

        return $role;
    }

    private function insertAssignment(User $user, FinanceScope $scope, Role $role): void
    {
        DB::table('model_has_roles')->updateOrInsert(
            [
                'role_id' => $role->id,
                'model_type' => $user->getMorphClass(),
                'model_id' => $user->id,
                'finance_scope_id' => $scope->id,
            ],
            [
                'project_id' => $this->projectIdForScope($scope),
            ],
        );
    }

    private function deleteAssignments(User $user, FinanceScope $scope): void
    {
        DB::table('model_has_roles')
            ->where('finance_scope_id', $scope->id)
            ->where('model_type', $user->getMorphClass())
            ->where('model_id', $user->id)
            ->delete();
    }

    private function projectIdForScope(FinanceScope $scope): int
    {
        return (int) ($scope->projects()->value('id') ?? 0);
    }

    private function forgetAssignments(User $user): void
    {
        $this->permissionRegistrar->forgetCachedPermissions();
        $user->unsetRelation('roles');
        $user->unsetRelation('permissions');
    }
}
