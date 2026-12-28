<?php

namespace App\Http\Controllers\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Enums\FinanceScopeType;
use App\Http\Controllers\Controller;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Services\Reports\RollUpReportService;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class RollUpReportController extends Controller
{
    public function __construct(
        private readonly RollUpReportService $rollUpReportService,
    ) {}

    public function index(Request $request): Response
    {
        $organization = $this->resolveOrganization($request);
        $permissions = app(PermissionProvider::class);
        $actor = $request->user();
        $member = FinanceScopeMember::query()->where('finance_scope_id', $organization->id)
            ->where('user_id', $actor->id)->where('status', 'active')->exists();
        $scoped = $member && $permissions->canInScope($actor, $organization, 'reports.rollup.view');
        abort_unless($scoped, 403);
        $filters = $request->only(['date_from', 'date_to', 'type', 'currency']);

        return DB::transaction(function () use ($organization, $permissions, $actor, $filters, $request): Response {
            $active = \App\Models\User::query()->whereKey($actor->id)->where('status', 'active')->lockForUpdate()->exists();
            $member = FinanceScopeMember::query()->where('finance_scope_id', $organization->id)
                ->where('user_id', $actor->id)->where('status', 'active')->lockForUpdate()->exists();
            abort_unless($active && $member && app(ScopedPermissionReadLock::class)->allows($actor, $organization, 'reports.rollup.view'), 403);

            return Inertia::render('Organizations/RollUpReport', [
            'organization' => [
                'id' => $organization->id,
                'name' => $organization->name,
                'code' => $organization->code,
                'routes' => $this->organizationRoutes($organization),
            ],
            'report' => $this->rollUpReportService->handle($organization, $request->user(), $filters),
            'can_override' => $member && $permissions->canInScope($actor, $organization, 'categories.update'),
            'can_export' => $member && $permissions->canInScope($actor, $organization, 'reports.export'),
            'target_sub_categories' => app(CategoryMappingController::class)->targetSubCategories((int) $organization->id),
            ]);
        });
    }

    private function resolveOrganization(Request $request): FinanceScope
    {
        $organization = $request->route('organization');

        abort_unless($organization instanceof FinanceScope && $organization->type === FinanceScopeType::Organization, 404);

        return $organization;
    }

    /**
     * @return array<string, string>
     */
    private function organizationRoutes(FinanceScope $organization): array
    {
        $basePath = "/organizations/{$organization->code}";

        return [
            'category_mappings' => "{$basePath}/category-mappings",
            'roll_up_report' => "{$basePath}/roll-up-report",
            'transaction_category_overrides' => "{$basePath}/transaction-category-overrides",
        ];
    }
}
