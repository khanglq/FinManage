<?php

namespace App\Services\Scopes;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\Project;

final class ProjectFinanceScopeService
{
    public function ensureFor(Project $project): FinanceScope
    {
        $scope = $project->finance_scope_id
            ? FinanceScope::query()->find($project->finance_scope_id)
            : null;
        if (! $scope || $scope->type !== FinanceScopeType::Project) {
            throw new \LogicException('A project must have an explicit project finance scope.');
        }

        return $scope;
    }
}
