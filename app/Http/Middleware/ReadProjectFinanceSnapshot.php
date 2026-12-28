<?php

namespace App\Http\Middleware;

use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\User;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use App\Services\Scopes\BusinessClock;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class ReadProjectFinanceSnapshot
{
    public function handle(Request $request, Closure $next): Response
    {
        $project = $request->route('project');
        abort_unless($project instanceof Project, 404);
        $scopeId = (int) $project->finance_scope_id;
        $parentId = (int) FinanceScope::query()->whereKey($scopeId)->value('parent_scope_id');
        abort_unless($scopeId > 0 && $parentId > 0, 404);
        $permission = match ($request->route()->getName()) {
            'projects.show' => 'dashboard.view',
            'projects.accounts.index' => 'accounts.view',
            'projects.budgets.index' => 'budgets.view',
            'projects.goals.index' => 'goals.view',
            'projects.transactions.index' => 'transactions.view',
            'projects.transactions.export' => 'transactions.export',
            'projects.transactions.import-template' => 'transactions.import',
            'projects.reports.index' => 'reports.categories.view',
            'projects.reports.export' => 'reports.categories.view',
            'projects.reports.hub' => 'reports.categories.view',
            'projects.reports.analysis' => 'reports.categories.view',
            'projects.reports.accounts' => 'reports.categories.view',
            'projects.reports.accounts.export' => 'reports.categories.view',
            'projects.reports.budgets' => 'reports.categories.view',
            'projects.reports.budgets.export' => 'reports.categories.view',
            'projects.reports.transactions' => 'reports.categories.view',
            'projects.reports.transactions.export' => 'reports.categories.view',
            'projects.mapping-status.index' => 'reports.categories.view',
            default => abort(403),
        };

        return DB::transaction(function () use ($request, $next, $project, $scopeId, $parentId, $permission): Response {
            $scopeIds = array_values(array_unique([$scopeId, $parentId]));
            sort($scopeIds, SORT_NUMERIC);
            foreach ($scopeIds as $id) {
                FinanceScope::query()->lockForUpdate()->findOrFail($id);
            }
            $scope = FinanceScope::query()->findOrFail($scopeId);
            $parent = FinanceScope::query()->findOrFail($parentId);
            abort_unless((int) $scope->parent_scope_id === $parentId, 409);
            $actor = User::query()->whereKey($request->user()?->id)->where('status', 'active')->first();
            $member = $actor && FinanceScopeMember::query()->where('finance_scope_id', $scopeId)
                ->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->exists();
            abort_unless($member && app(ScopedPermissionReadLock::class)->allows($actor, $scope, $permission), 404);
            if ($request->routeIs('projects.reports.transactions', 'projects.reports.transactions.export')) {
                abort_unless(app(ScopedPermissionReadLock::class)->allows($actor, $scope, 'transactions.view'), 403);
            }
            if ($request->routeIs('projects.reports.accounts', 'projects.reports.accounts.export')) {
                abort_unless(app(ScopedPermissionReadLock::class)->allows($actor, $scope, 'accounts.view'), 403);
            }
            if ($request->routeIs('projects.reports.budgets', 'projects.reports.budgets.export')) {
                abort_unless(app(ScopedPermissionReadLock::class)->allows($actor, $scope, 'budgets.view'), 403);
            }
            if ($request->routeIs('projects.reports.export', 'projects.reports.transactions.export', 'projects.reports.accounts.export', 'projects.reports.budgets.export')) {
                abort_unless(app(ScopedPermissionReadLock::class)->allows($actor, $scope, 'reports.export'), 403);
            }
            app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($actor, $scopeId);
            abort_if($scope->active_change_id !== null
                || ($request->routeIs('projects.mapping-status.index') && $parent->active_change_id !== null),
                409, __('lang.scope_change_in_progress'));

            $project = Project::query()->findOrFail($project->id);
            abort_unless((int) $project->finance_scope_id === $scopeId, 409);
            $project->setRelation('financeScope', $scope);
            $request->route()->setParameter('project', $project);
            $request->attributes->set('project', $project);
            $request->attributes->set('financeScope', $scope);
            $request->setUserResolver(fn () => $actor);
            $active = Inertia::getShared('activeScope');
            if (is_array($active) && ($active['kind'] ?? null) === 'project' && (int) ($active['id'] ?? 0) === $scopeId) {
                $active['businessTimezone'] = $scope->business_timezone;
                $active['settingsVersion'] = (int) $scope->settings_version;
                try { $active['businessToday'] = app(BusinessClock::class)->today($scope->business_timezone); }
                catch (\InvalidArgumentException) { $active['businessToday'] = null; }
                Inertia::share('activeScope', $active);
                $available = Inertia::getShared('availableScopes');
                if (is_array($available) && is_array($available['active'] ?? null)
                    && ($available['active']['kind'] ?? null) === 'project' && (int) ($available['active']['id'] ?? 0) === $scopeId) {
                    $available['active'] = $active;
                    Inertia::share('availableScopes', $available);
                }
            }

            return $next($request);
        }, attempts: 3);
    }
}
