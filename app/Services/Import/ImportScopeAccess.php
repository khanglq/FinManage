<?php

namespace App\Services\Import;

use App\Contracts\Auth\PermissionProvider;
use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\User;
use App\Services\Projects\ProjectAccessService;

final class ImportScopeAccess
{
    public function authorize(User $actor, ?Project $project, ?FinanceScope $organization = null): FinanceScope
    {
        $permissions = app(PermissionProvider::class);
        if ($project === null) {
            abort_unless($organization !== null, 404);
            $scope = $organization;
            $activeMember = FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
                ->where('user_id', $actor->id)->where('status', 'active')->exists();
            abort_unless($scope->type === FinanceScopeType::Organization && $scope->status === 'active' && $activeMember
                && $permissions->canInScope($actor, $scope, 'transactions.import')
                && $permissions->canInScope($actor, $scope, 'transactions.create'), 403);

            return $scope;
        }

        abort_if($organization !== null, 404);

        $project = Project::query()->findOrFail($project->id);
        $scope = FinanceScope::query()->findOrFail($project->finance_scope_id);
        $parent = FinanceScope::query()->whereKey($scope->parent_scope_id)
            ->where('type', FinanceScopeType::Organization->value)->where('status', 'active')->exists();
        $activeMember = FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
            ->where('user_id', $actor->id)->where('status', 'active')->exists();
        abort_unless($scope->type === FinanceScopeType::Project && $scope->status === 'active' && $parent
            && app(ProjectAccessService::class)->canAccess($actor, $project) && $activeMember
            && $permissions->canInScope($actor, $scope, 'transactions.import')
            && $permissions->canInScope($actor, $scope, 'transactions.create'), 403);

        return $scope;
    }
}
