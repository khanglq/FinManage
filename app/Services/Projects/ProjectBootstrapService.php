<?php

namespace App\Services\Projects;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ProjectBootstrapService
{
    public function __construct(private readonly PermissionProvider $permissions) {}

    public function bootstrapCreator(Project $project, User $creator): Role
    {
        return DB::transaction(function () use ($project, $creator): Role {
            $role = Role::query()->firstOrCreate(
                [
                    'project_id' => $project->id,
                    'finance_scope_id' => $project->finance_scope_id,
                    'name' => 'project-manager',
                    'guard_name' => 'web',
                ],
                [
                    'slug' => "project-{$project->id}-manager",
                    'display_name' => 'Project Manager',
                    'description' => 'Default manager role created with the project.',
                    'is_system' => false,
                ],
            );

            if ($role->wasRecentlyCreated) {
                $role->givePermissionTo($this->projectManagerPermissions());
            } else {
                $role->syncPermissions($this->projectManagerPermissions());
            }
            $scope = $project->financeScope()->firstOrFail();
            if ($this->permissions->hasRoleAssignment($creator, $scope)) {
                $this->permissions->replaceRole($creator, $scope, $role->id);
            } else {
                $this->permissions->assignRole($creator, $scope, $role->id);
            }

            return $role->refresh();
        });
    }

    /**
     * @return list<string>
     */
    private function projectManagerPermissions(): array
    {
        return [
            'dashboard.view',
            'projects.view',
            'projects.update',
            'projects.delete',
            'projects.members.manage',
            'projects.roles.manage',
            'accounts.view',
            'accounts.create',
            'accounts.update',
            'accounts.delete',
            'categories.view',
            'categories.create',
            'categories.update',
            'categories.delete',
            'transactions.view',
            'transactions.create',
            'transactions.update',
            'transactions.delete',
            'transactions.import',
            'transactions.export',
            'transactions.pay',
            'budgets.view',
            'budgets.create',
            'budgets.update',
            'budgets.delete',
            'goals.view',
            'goals.create',
            'goals.update',
            'goals.delete',
            'goals.deposit',
            'reports.categories.view',
        ];
    }
}
