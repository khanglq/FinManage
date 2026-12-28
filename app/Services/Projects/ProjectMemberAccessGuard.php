<?php

namespace App\Services\Projects;

use App\Enums\FinanceScopeType;
use App\Finance\FinanceContext;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use App\Services\Scopes\ScopeWriteFence;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProjectMemberAccessGuard
{
    public function lock(User $actor, Project $project): array
    {
        $scopeId = (int) $project->finance_scope_id;
        $parentId = (int) FinanceScope::query()->whereKey($scopeId)->value('parent_scope_id');
        abort_unless($parentId > 0, 404);
        return app(ScopeWriteFence::class)->run([$parentId, $scopeId], function () use ($actor, $project, $scopeId, $parentId): array {
            $project = Project::query()->lockForUpdate()->findOrFail($project->id);
            abort_unless((int) $project->finance_scope_id === $scopeId, 409);
            $scope = FinanceScope::query()->lockForUpdate()->findOrFail($scopeId);
            abort_unless((int) $scope->parent_scope_id === $parentId, 409);
            $this->assertActiveScope($scope);
            app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($actor, (int) $scope->id, 'member');
            $active = User::query()->whereKey($actor->id)->where('status', 'active')->exists();
            $membership = FinanceScopeMember::query()->where('finance_scope_id', $scope->id)->where('user_id', $actor->id)
                ->where('status', 'active')->lockForUpdate()->exists();
            abort_unless($active && $membership && app(ScopedPermissionReadLock::class)->allows($actor, $scope, 'projects.members.manage'), 403);

            return [$project, $scope];
        });
    }

    public function assertActiveScope(FinanceScope $scope): void
    {
        abort_unless($this->isActiveScope($scope), 404);
    }

    public function invitationAvailable(Project $project, FinanceScope $scope): bool
    {
        return $project->status === 'active' && $this->isActiveScope($scope);
    }

    public function assertInvitationAvailable(Project $project, FinanceScope $scope): void
    {
        if (! $this->invitationAvailable($project, $scope)) {
            throw ValidationException::withMessages(['invitation' => __('lang.project_invitation_scope_unavailable')]);
        }
    }

    private function isActiveScope(FinanceScope $scope): bool
    {
        $query = FinanceScope::query()->whereKey($scope->parent_scope_id)
            ->where('type', FinanceScopeType::Organization->value)->where('status', 'active');
        $parentActive = (DB::transactionLevel() > 0 ? $query->sharedLock() : $query)->first(['id']) !== null;
        return $scope->type === FinanceScopeType::Project && $scope->status === 'active' && $parentActive;
    }

    public function assertRoleDelegable(User $actor, Project $project, Role $role): void
    {
        $scope = $project->financeScope;
        foreach ($role->permissions()->pluck('name') as $permission) {
            if (! app(ScopedPermissionReadLock::class)->allows($actor, $scope, $permission)) {
                throw ValidationException::withMessages(['role_id' => __('lang.role_delegation_exceeds_permissions')]);
            }
        }
        $selection = app(CategoryScopeService::class)->forUser($actor, FinanceContext::project($project));
        foreach ($role->categoryPermissions()->lockForUpdate()->get() as $grant) {
            $allowed = $grant->category_id ? $selection->categoryIds() : $selection->allowedSubCategoryIds();
            if (! in_array((int) ($grant->category_id ?: $grant->sub_category_id), $allowed, true)) {
                throw ValidationException::withMessages(['role_id' => __('lang.role_delegation_exceeds_categories')]);
            }
        }
    }
}
