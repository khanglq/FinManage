<?php

namespace App\Services\Auth;

use App\Contracts\Auth\PermissionProvider;
use App\Enums\FinanceScopeType;
use App\Finance\FinanceContext;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RolePermissionService
{
    public function __construct(
        private readonly CategoryScopeNormalizer $categoryScopeNormalizer,
        private readonly PermissionProvider $permissions,
    ) {}

    public function create(array $data): Role
    {
        return DB::transaction(function () use ($data): Role {
            $role = Role::create([
                'name' => $data['name'],
                'slug' => $data['name'],
                'guard_name' => 'web',
                'display_name' => $data['display_name'],
                'description' => $data['description'] ?? null,
                'is_system' => false,
            ]);

            $role->syncPermissions($data['permissions'] ?? []);

            return $role->refresh();
        });
    }

    public function createForProject(Project $project, array $data): Role
    {
        return DB::transaction(function () use ($project, $data): Role {
            $role = Role::create([
                'project_id' => $project->id,
                'finance_scope_id' => $project->finance_scope_id,
                'name' => $data['name'],
                'slug' => 'project-'.$project->id.'-'.$data['name'],
                'guard_name' => 'web',
                'display_name' => $data['display_name'],
                'description' => $data['description'] ?? null,
                'is_system' => false,
            ]);

            $role->syncPermissions($data['permissions'] ?? []);
            $this->syncCategoryScope($role, $data['category_scope'] ?? []);

            return $role->refresh();
        });
    }

    public function update(Role $role, array $data): Role
    {
        $permissions = $data['permissions'] ?? [];

        return DB::transaction(function () use ($role, $data, $permissions): Role {
            if ($role->project_id === null && $role->finance_scope_id === null) {
                $guard = app(SystemUserManagerGuard::class);
                $guard->lock();
                $role = Role::query()->lockForUpdate()->findOrFail($role->id);
                $guard->assertRoleChangePreservesManagers($role, $permissions);
            }
            $this->assertRoleManagerWouldRemain($role, $permissions);
            $role->update([
                'name' => $data['name'],
                'slug' => $role->project_id ? 'project-'.$role->project_id.'-'.$data['name'] : $data['name'],
                'display_name' => $data['display_name'],
                'description' => $data['description'] ?? null,
            ]);

            $role->syncPermissions($permissions);
            if ($role->project_id) {
                $this->syncCategoryScope($role, $data['category_scope'] ?? []);
            }

            return $role->refresh();
        });
    }

    public function delete(Role $role): void
    {
        if ($role->name === 'admin' || $role->is_system) {
            throw ValidationException::withMessages(['role' => __('lang.role_delete_blocked')]);
        }

        DB::transaction(function () use ($role): void {
            if ($role->project_id === null && $role->finance_scope_id === null) {
                $guard = app(SystemUserManagerGuard::class);
                $guard->lock();
                $role = Role::query()->lockForUpdate()->findOrFail($role->id);
                $guard->assertRoleChangePreservesManagers($role, []);
            }
            $this->assertRoleManagerWouldRemain($role, []);
            $role->delete();
        });
    }

    public function roleHasProjectManagementPermission(Role $role): bool
    {
        return $this->roleHasAnyPermission($role, $this->projectManagerPermissions());
    }

    public function anotherActiveProjectManagerExists(Project $project, ?User $excludingUser = null, ?Role $excludingRole = null): bool
    {
        $project->loadMissing('financeScope');

        if ($project->financeScope === null) {
            return false;
        }

        $candidateIds = $this->permissions->userIdsForScope($project->financeScope);

        if ($candidateIds === []) {
            return false;
        }

        $query = User::query()
            ->whereIn('id', $candidateIds)
            ->whereNull('users.deleted_at')
            ->where('users.status', 'active')
            ->whereExists(fn ($members) => $members->selectRaw('1')
                ->from('finance_scope_members')
                ->whereColumn('finance_scope_members.user_id', 'users.id')
                ->where('finance_scope_members.finance_scope_id', $project->finance_scope_id)
                ->where('finance_scope_members.status', 'active'));

        if ($excludingUser) {
            $query->where('users.id', '!=', $excludingUser->id);
        }

        return $query
            ->get()
            ->contains(fn (User $candidate): bool => $this->roleIdsHaveAnyPermission(
                $this->permissions->roleIdsForUserInScope($candidate, $project->financeScope),
                $this->projectManagerPermissions(),
                $excludingRole,
            ));
    }

    public function syncCategoryScope(Role $role, array $rawNodes): CategoryScopeSelection
    {
        $scopeId = (int) ($role->finance_scope_id ?? 0);
        if ($scopeId <= 0) {
            throw new \LogicException('Role category grants require a shared finance scope.');
        }
        $scope = FinanceScope::query()->findOrFail($scopeId);
        $context = match ($scope->type) {
            FinanceScopeType::Organization => FinanceContext::organization($scope),
            FinanceScopeType::Project => FinanceContext::project($scope),
            FinanceScopeType::Team => FinanceContext::team($scope),
            default => throw new \LogicException('Role category grants require a shared finance scope.'),
        };
        $selection = $this->categoryScopeNormalizer->normalize($rawNodes, $context);

        RoleCategoryPermission::query()->where('role_id', $role->id)->delete();

        foreach ($selection->categoryIds() as $categoryId) {
            RoleCategoryPermission::create([
                'role_id' => $role->id,
                'category_id' => $categoryId,
                'sub_category_id' => null,
            ]);
        }

        foreach ($selection->subCategoryIds() as $subCategoryId) {
            RoleCategoryPermission::create([
                'role_id' => $role->id,
                'category_id' => null,
                'sub_category_id' => $subCategoryId,
            ]);
        }

        return $selection;
    }

    private function assertRoleManagerWouldRemain(Role $role, array $nextPermissions): void
    {
        if ($role->project_id) {
            $this->assertProjectManagerWouldRemain($role, $nextPermissions);

            return;
        }

        if (! $this->roleHasAnyPermission($role, ['settings.roles.manage']) || in_array('settings.roles.manage', $nextPermissions, true)) {
            return;
        }

        $candidateIds = $this->permissions->userIdsForSystem();

        if ($candidateIds === []) {
            throw ValidationException::withMessages(['role' => __('lang.role_last_manager_blocked')]);
        }

        $anotherActiveManagerExists = User::query()
            ->whereIn('id', $candidateIds)
            ->whereNull('users.deleted_at')
            ->where('users.status', 'active')
            ->get()
            ->contains(fn (User $candidate): bool => $this->roleIdsHaveAnyPermission(
                $this->permissions->roleIdsForUserInSystem($candidate),
                ['settings.roles.manage'],
                $role,
            ));

        if (! $anotherActiveManagerExists) {
            throw ValidationException::withMessages(['role' => __('lang.role_last_manager_blocked')]);
        }
    }

    private function assertProjectManagerWouldRemain(Role $role, array $nextPermissions): void
    {
        $nextStillManagesProject = collect($nextPermissions)
            ->intersect($this->projectManagerPermissions())
            ->isNotEmpty();

        if (! $this->roleHasProjectManagementPermission($role) || $nextStillManagesProject) {
            return;
        }

        $project = Project::query()->find($role->project_id);

        if ($project && $this->anotherActiveProjectManagerExists($project, excludingRole: $role)) {
            return;
        }

        throw ValidationException::withMessages(['role' => __('lang.project_last_manager_blocked')]);
    }

    private function roleHasAnyPermission(Role $role, array $permissions): bool
    {
        return $role->permissions()
            ->whereIn('name', $permissions)
            ->exists();
    }

    /**
     * @param  list<int>  $roleIds
     * @param  list<string>  $permissions
     */
    private function roleIdsHaveAnyPermission(array $roleIds, array $permissions, ?Role $excludingRole = null): bool
    {
        $roleIds = collect($roleIds)
            ->when($excludingRole !== null, fn ($ids) => $ids->reject(fn (int $roleId): bool => $roleId === (int) $excludingRole->id))
            ->values()
            ->all();

        if ($roleIds === []) {
            return false;
        }

        return Role::query()
            ->whereKey($roleIds)
            ->whereHas('permissions', fn ($query) => $query->whereIn('name', $permissions))
            ->exists();
    }

    /**
     * @return list<string>
     */
    private function projectManagerPermissions(): array
    {
        return ['projects.members.manage', 'projects.roles.manage'];
    }
}
