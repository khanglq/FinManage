<?php

namespace App\Http\Middleware;

use App\Contracts\Auth\PermissionProvider;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\User;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use App\Services\Scopes\BusinessClock;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class ReadOrganizationFinanceSnapshot
{
    public function handle(Request $request, Closure $next): Response
    {
        $organization = $request->route('organization');
        abort_unless($organization instanceof FinanceScope && $request->user() instanceof User, 404);
        $permission = match ($request->route()->getName()) {
            'organizations.accounts.index' => 'accounts.view',
            'organizations.accounts.show' => 'accounts.view',
            'organizations.budgets.index' => 'budgets.view',
            'organizations.goals.index' => 'goals.view',
            'organizations.transactions.index' => 'transactions.view',
            'organizations.transactions.export' => 'transactions.export',
            'organizations.transactions.import-template' => 'transactions.import',
            'organizations.reports.index' => 'reports.view',
            'organizations.reports.accounts' => 'reports.accounts.view',
            'organizations.reports.accounts.export' => 'reports.accounts.view',
            'organizations.reports.export' => app(\App\Http\Controllers\ReportController::class)->permissionForReport((string) $request->route('report')) ?? abort(404),
            'organizations.reports.monthly' => 'reports.monthly.view',
            'organizations.reports.income-vs-expense' => 'reports.income-vs-expense.view',
            'organizations.reports.categories' => 'reports.categories.view',
            'organizations.reports.transactions', 'organizations.reports.income', 'organizations.reports.expense',
            'organizations.reports.upcoming-income', 'organizations.reports.upcoming-expense' => 'reports.transactions.view',
            'organizations.calendar.index', 'organizations.calendar.events' => 'calendar.view',
            default => abort(403),
        };
        abort_unless(app(PermissionProvider::class)->canInScope($request->user(), $organization, $permission), 403);
        if ($request->routeIs('organizations.accounts.show', 'organizations.transactions.export')) {
            abort_unless(app(PermissionProvider::class)->canInScope($request->user(), $organization, 'transactions.view'), 403);
        }
        if ($request->routeIs('organizations.reports.accounts.export', 'organizations.reports.export')) {
            abort_unless(app(PermissionProvider::class)->canInScope($request->user(), $organization, 'reports.export'), 403);
        }
        if ($request->routeIs('organizations.transactions.import-template')) {
            abort_unless(app(PermissionProvider::class)->canInScope($request->user(), $organization, 'transactions.create'), 403);
        }

        return DB::transaction(function () use ($request, $next, $organization, $permission): Response {
            $scope = FinanceScope::query()->lockForUpdate()->findOrFail($organization->id);
            $actor = User::query()->whereKey($request->user()->id)->where('status', 'active')->first();
            $member = $actor && FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
                ->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->exists();
            abort_unless($member && app(ScopedPermissionReadLock::class)->allows($actor, $scope, $permission), 403);
            if ($request->routeIs('organizations.accounts.show', 'organizations.transactions.export')) {
                abort_unless(app(ScopedPermissionReadLock::class)->allows($actor, $scope, 'transactions.view'), 403);
            }
            if ($request->routeIs('organizations.reports.accounts.export', 'organizations.reports.export')) {
                abort_unless(app(ScopedPermissionReadLock::class)->allows($actor, $scope, 'reports.export'), 403);
            }
            if ($request->routeIs('organizations.transactions.import-template')) {
                abort_unless(app(ScopedPermissionReadLock::class)->allows($actor, $scope, 'transactions.create'), 403);
            }
            app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($actor, (int) $scope->id);
            abort_if($scope->active_change_id !== null, 409, __('lang.scope_change_in_progress'));
            $request->route()->setParameter('organization', $scope);
            $request->attributes->set('financeScope', $scope);
            $request->setUserResolver(fn () => $actor);
            $active = Inertia::getShared('activeScope');
            if (is_array($active) && ($active['kind'] ?? null) === 'organization' && (int) ($active['id'] ?? 0) === (int) $scope->id) {
                $active['businessTimezone'] = $scope->business_timezone;
                $active['settingsVersion'] = (int) $scope->settings_version;
                try { $active['businessToday'] = app(BusinessClock::class)->today($scope->business_timezone); }
                catch (\InvalidArgumentException) { $active['businessToday'] = null; }
                Inertia::share('activeScope', $active);
                $available = Inertia::getShared('availableScopes');
                if (is_array($available) && is_array($available['active'] ?? null)
                    && ($available['active']['kind'] ?? null) === 'organization' && (int) ($available['active']['id'] ?? 0) === (int) $scope->id) {
                    $available['active'] = $active;
                    Inertia::share('availableScopes', $available);
                }
            }

            return $next($request);
        }, attempts: 3);
    }
}
