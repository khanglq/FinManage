<?php

namespace App\Services\Projects;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Project;
use App\Models\FinanceScopeMember;
use App\Models\User;
use App\Services\Scopes\ScopeAccessService;
use Illuminate\Database\Eloquent\Collection;

class ProjectAccessService
{
    public function __construct(
        private readonly PermissionProvider $permissions,
        private readonly ScopeAccessService $scopeAccessService,
    ) {}

    /**
     * @return Collection<int, Project>
     */
    public function accessibleProjects(User $user, bool $withArchived = false): Collection
    {
        $projects = $withArchived ? Project::withTrashed() : Project::query();

        $scopeIds = $this->scopeAccessService
            ->accessibleScopes($user, 'project')
            ->pluck('id')
            ->all();

        return $projects
            ->whereIn('finance_scope_id', $scopeIds)
            ->orderBy('name')
            ->get();
    }

    public function canAccess(User $user, Project $project): bool
    {
        return $project->financeScope
            ? $this->scopeAccessService->canAccess($user, $project->financeScope)
            : false;
    }

    public function canOpenIndex(User $user): bool
    {
        if ($this->hasGlobalProjectsView($user) || $this->hasGlobalProjectsCreate($user)) {
            return true;
        }

        if ($this->creatableOrganizations($user)->isNotEmpty()) {
            return true;
        }

        return $this->accessibleProjects($user)->isNotEmpty();
    }

    public function creatableOrganizations(User $user): Collection
    {
        $membershipIds = FinanceScopeMember::query()->where('user_id', $user->id)->where('status', 'active')
            ->pluck('finance_scope_id')->map(fn ($id): int => (int) $id)->all();
        return $this->scopeAccessService->accessibleScopes($user, 'organization')
            ->filter(fn ($scope) => $scope->status === 'active' && in_array((int) $scope->id, $membershipIds, true)
                && $this->permissions->canInScope($user, $scope, 'projects.create'));
    }

    private function hasGlobalProjectsView(User $user): bool
    {
        return $this->permissions->canInSystem($user, 'projects.view');
    }

    private function hasGlobalProjectsCreate(User $user): bool
    {
        return $this->permissions->canInSystem($user, 'projects.create');
    }
}
