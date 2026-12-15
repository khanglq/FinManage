<?php

namespace App\Http\Middleware;

use App\Models\Project;
use App\Services\Auth\PermissionTeamContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveProjectContext
{
    public function __construct(private readonly PermissionTeamContext $permissionTeamContext) {}

    public function handle(Request $request, Closure $next): Response
    {
        $project = $request->route('project');

        abort_unless($project instanceof Project, 404);
        abort_unless($project->financeScope, 404);

        $request->attributes->set('project', $project);
        $request->attributes->set('financeScope', $project->financeScope);

        return $this->permissionTeamContext->runForProject(
            $project,
            fn (): Response => $next($request),
        );
    }
}
