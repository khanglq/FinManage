<?php

namespace App\Services\Projects;

use App\Models\FinanceScope;
use App\Models\Project;
use App\Services\Scopes\ScopeWriteFence;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Hold the parent and Project scopes in a common order for the caller's transaction. */
final class ProjectScopeWriteLock
{
    /** @return array{Project, FinanceScope} */
    public function acquire(Project $project, bool $countWrite = true): array
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Project scope locks require a caller-owned transaction.');
        }
        $scopeId = (int) $project->finance_scope_id;
        $parentId = (int) FinanceScope::query()->whereKey($scopeId)->value('parent_scope_id');
        abort_unless($parentId > 0, 404);

        return app(ScopeWriteFence::class)->run([$parentId, $scopeId], function () use ($project, $scopeId, $parentId): array {
            $scope = FinanceScope::query()->lockForUpdate()->findOrFail($scopeId);
            abort_unless((int) $scope->parent_scope_id === $parentId, 409);
            $project = Project::query()->lockForUpdate()->findOrFail($project->id);
            abort_unless((int) $project->finance_scope_id === $scopeId, 409);

            return [$project, $scope];
        }, didWrite: static fn (): bool => $countWrite);
    }
}
