<?php

namespace App\Services\Auth;

use App\Models\Project;
use Closure;
use RuntimeException;

class PermissionTeamContext
{
    public function __construct(private readonly PermissionScopeContext $permissionScopeContext) {}

    public function runGlobal(Closure $callback): mixed
    {
        return $this->permissionScopeContext->runSystem($callback);
    }

    public function runForProject(Project $project, Closure $callback): mixed
    {
        $scopeId = $project->finance_scope_id;

        if (! $scopeId) {
            throw new RuntimeException("Project [{$project->id}] does not have a finance scope.");
        }

        return $this->permissionScopeContext->runForScope((int) $scopeId, $callback);
    }

    public function setGlobal(): void
    {
        $this->permissionScopeContext->setSystem();
    }
}
