<?php

namespace App\Http\Middleware;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class EnsureProjectFinanceWritable
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        $project = $request->route('project');
        abort_unless($project instanceof Project, 404);

        return DB::transaction(function () use ($project, $request, $next): Response {
            $lockedProject = Project::query()->lockForUpdate()->findOrFail($project->id);
            $scope = FinanceScope::query()->lockForUpdate()->findOrFail($lockedProject->finance_scope_id);
            $parent = FinanceScope::query()->whereKey($scope->parent_scope_id)->sharedLock()->first();
            $member = FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
                ->where('user_id', $request->user()?->id)->where('status', 'active')->lockForUpdate()->exists();

            abort_unless($member && $lockedProject->status === 'active'
                && $scope->type === FinanceScopeType::Project && $scope->status === 'active'
                && $parent?->type === FinanceScopeType::Organization && $parent->status === 'active', 404);

            return $next($request);
        });
    }
}
