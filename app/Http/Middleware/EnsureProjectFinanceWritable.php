<?php

namespace App\Http\Middleware;

use App\Enums\FinanceScopeType;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\User;
use App\Services\Scopes\ScopeWriteFence;
use Closure;
use Illuminate\Http\Request;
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

        $scopeId = (int) $project->finance_scope_id;
        $parentId = (int) FinanceScope::query()->whereKey($scopeId)->value('parent_scope_id');
        abort_unless($scopeId > 0 && $parentId > 0, 404);

        $permission = match ($request->route()->getName()) {
            'projects.accounts.store' => 'accounts.create',
            'projects.accounts.update' => 'accounts.update',
            'projects.accounts.destroy' => 'accounts.delete',
            'projects.budgets.store' => 'budgets.create',
            'projects.budgets.update' => 'budgets.update',
            'projects.budgets.destroy' => 'budgets.delete',
            'projects.goals.store' => 'goals.create',
            'projects.goals.update' => 'goals.update',
            'projects.goals.destroy' => 'goals.delete',
            'projects.goals.deposit' => 'goals.deposit',
            default => abort(403),
        };

        return app(ScopeWriteFence::class)->run([$parentId, $scopeId], fn (): Response => $next($request),
            didWrite: static fn (): bool => false,
            authorizeBeforeConflict: function () use ($project, $request, $scopeId, $parentId, $permission): void {
                $scope = FinanceScope::query()->findOrFail($scopeId);
                $lockedProject = Project::query()->lockForUpdate()->findOrFail($project->id);
                $parent = FinanceScope::query()->find($parentId);
                abort_unless((int) $lockedProject->finance_scope_id === $scopeId && (int) $scope->parent_scope_id === $parentId, 409);
                $member = FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
                    ->where('user_id', $request->user()?->id)->where('status', 'active')->lockForUpdate()->exists();

                abort_unless($member && $lockedProject->status === 'active'
                    && $scope->type === FinanceScopeType::Project && $scope->status === 'active'
                    && $parent?->type === FinanceScopeType::Organization && $parent->status === 'active', 404);
                $actor = User::query()->whereKey($request->user()?->id)->where('status', 'active')->lockForUpdate()->first();
                abort_unless($actor && app(ScopedPermissionReadLock::class)->allows($actor, $scope, $permission), 403);
            });
    }
}
