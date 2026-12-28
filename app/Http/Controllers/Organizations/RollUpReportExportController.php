<?php

namespace App\Http\Controllers\Organizations;

use App\Enums\FinanceScopeType;
use App\Http\Controllers\Controller;
use App\Infrastructure\Auth\CategoryScopeSnapshotLock;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\User;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use App\Services\Reports\RollUpReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class RollUpReportExportController extends Controller
{
    public function __invoke(Request $request, FinanceScope $organization): StreamedResponse
    {
        abort_unless($organization->type === FinanceScopeType::Organization, 404);
        $filters = $request->only(['date_from', 'date_to', 'type', 'currency']);
        $this->read($request, $organization, fn ($scope, $actor) => app(RollUpReportService::class)->handle($scope, $actor, $filters));
        return response()->streamDownload(function () use ($request, $organization, $filters): void {
            $this->read($request, $organization, function ($scope, $actor) use ($filters): void {
                $report = app(RollUpReportService::class)->handle($scope, $actor, $filters);
                $out = fopen('php://output', 'wb');
                fputcsv($out, [__('lang.category'), __('lang.sub_category'), __('lang.currency'), __('lang.income'),
                    __('lang.expense'), __('lang.net_total'), __('lang.transactions')], escape: '');
                foreach ($report['rows'] as $row) {
                    $unknown = $row['currency'] === 'UNKNOWN';
                    $label = $row['is_unmapped'] ? __('lang.unmapped') : null;
                    fputcsv($out, [$this->safe($label ?? $row['category']), $this->safe($label ?? $row['sub_category']), $row['currency'],
                        $unknown ? '' : $row['income_total'], $unknown ? '' : $row['expense_total'],
                        $unknown ? '' : $row['net_total'], $row['transactions_count']], escape: '');
                }
                fclose($out);
            });
        }, 'organization-rollup.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function read(Request $request, FinanceScope $organization, callable $callback): mixed
    {
        return DB::transaction(function () use ($request, $organization, $callback) {
            $snapshot = FinanceScope::query()->where(fn ($query) => $query->whereKey($organization->id)
                ->orWhere('parent_scope_id', $organization->id))->orderBy('id')->get()->keyBy('id');
            $scopes = [];
            foreach ($snapshot->keys() as $id) $scopes[$id] = FinanceScope::query()->lockForUpdate()->findOrFail($id);
            $scope = $scopes[$organization->id] ?? abort(404);
            $actor = User::query()->whereKey($request->user()?->id)->where('status', 'active')->lockForUpdate()->first();
            abort_unless($actor && FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
                ->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->exists(), 403);
            $permissions = app(ScopedPermissionReadLock::class);
            abort_unless($permissions->allows($actor, $scope, 'reports.rollup.view')
                && $permissions->allows($actor, $scope, 'reports.export'), 403);
            app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($actor, (int) $scope->id);
            abort_unless(app(CategoryScopeSnapshotLock::class)->matches((int) $scope->id), 409);
            foreach ($scopes as $id => $current) {
                if ((int) $id !== (int) $scope->id) {
                    $member = FinanceScopeMember::query()->where('finance_scope_id', $id)->where('user_id', $actor->id)
                        ->where('status', 'active')->lockForUpdate()->exists();
                    if (! $member || ! $permissions->allows($actor, $current, 'reports.categories.view')) continue;
                }
                $old = $snapshot[$id];
                abort_unless((int) $old->data_revision === (int) $current->data_revision
                    && (int) $old->settings_version === (int) $current->settings_version, 409);
                abort_if($current->active_change_id !== null, 409, __('lang.scope_change_in_progress'));
            }
            return $callback($scope, $actor);
        }, attempts: 3);
    }

    private function safe(?string $value): string
    {
        $value ??= '';
        return preg_match('/^[\s\x00-\x1f]*[=+@\-]/u', $value) ? "'".$value : $value;
    }
}
