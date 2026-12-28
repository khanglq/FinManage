<?php

namespace App\Http\Controllers\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Http\Controllers\ReportController;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\User;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrganizationAggregateReportExportController
{
    public function __invoke(Request $request, FinanceScope $organization, string $report, ReportController $controller): StreamedResponse
    {
        $initial = $controller->export($request, $report);
        $permission = $controller->permissionForReport($report);
        abort_unless($permission !== null, 404);

        return response()->streamDownload(function () use ($request, $organization, $report, $controller, $permission): void {
            DB::transaction(function () use ($request, $organization, $report, $controller, $permission): void {
                $scope = FinanceScope::query()->lockForUpdate()->findOrFail($organization->id);
                $actor = User::query()->whereKey($request->user()?->id)->where('status', 'active')->lockForUpdate()->first();
                $member = $actor && FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
                    ->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->exists();
                abort_unless($member && app(ScopedPermissionReadLock::class)->allows($actor, $scope, $permission)
                    && app(ScopedPermissionReadLock::class)->allows($actor, $scope, 'reports.export'), 403);
                app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($actor, (int) $scope->id);
                abort_if($scope->active_change_id !== null, 409, __('lang.scope_change_in_progress'));
                $request->setUserResolver(fn () => $actor);
                $request->attributes->set('financeScope', $scope);
                app(PermissionProvider::class)->runInScope($scope, function () use ($controller, $request, $report): void {
                    $controller->export($request, $report)->sendContent();
                });
            });
        }, null, $initial->headers->all());
    }
}
