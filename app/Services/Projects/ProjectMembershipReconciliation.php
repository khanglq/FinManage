<?php

namespace App\Services\Projects;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use InvalidArgumentException;
use LogicException;

class ProjectMembershipReconciliation
{
    public function inspect(FinanceScope $scope): array
    {
        if ($scope->type !== FinanceScopeType::Project) {
            throw new InvalidArgumentException('Expected a Project scope.');
        }

        $assignments = app(\App\Infrastructure\Auth\SpatiePermissionAssignments::class)->projectMemberAssignments($scope);

        return [
            'missing' => $assignments->whereNull('membership_id')->pluck('model_id')->map(fn ($id) => (int) $id)->all(),
            'inactive' => $assignments->whereNotNull('membership_id')->where('status', '!=', 'active')
                ->pluck('model_id')->map(fn ($id) => (int) $id)->all(),
        ];
    }

    public function apply(FinanceScope $scope): int
    {
        throw new LogicException('Project membership cannot be inferred from a role assignment.');
    }
}
