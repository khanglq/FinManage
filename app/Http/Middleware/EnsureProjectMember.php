<?php

namespace App\Http\Middleware;

use App\Contracts\Auth\PermissionProvider;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureProjectMember
{
    public function __construct(private readonly PermissionProvider $permissions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $project = $request->attributes->get('project') ?? $request->route('project');
        $user = $request->user();

        abort_unless($project instanceof Project && $user instanceof User, 404);

        $scope = $request->attributes->get('financeScope') ?? $project->financeScope;

        abort_unless($scope instanceof FinanceScope, 404);

        abort_unless(FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
            ->where('user_id', $user->id)->where('status', 'active')->exists()
            && $this->permissions->hasRoleAssignment($user, $scope), 404);

        return $next($request);
    }
}
