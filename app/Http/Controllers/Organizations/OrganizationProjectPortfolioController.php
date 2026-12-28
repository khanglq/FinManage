<?php

namespace App\Http\Controllers\Organizations;

use App\Enums\FinanceScopeType;
use App\Http\Controllers\Controller;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Services\Scopes\WorkspaceEntryResolver;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Support\Facades\DB;

final class OrganizationProjectPortfolioController extends Controller
{
    public function __invoke(Request $request, FinanceScope $organization): Response
    {
        abort_unless($organization->type === FinanceScopeType::Organization, 404);
        return DB::transaction(function () use ($request, $organization): Response {
        $actor = $request->user();
        $entry = app(WorkspaceEntryResolver::class);
        $entry->prime($actor);
        $projects = Project::query()->whereHas('financeScope', fn ($scope) => $scope->where('parent_scope_id', $organization->id))
            ->with(['financeScope.owner'])->orderBy('name')->get();
        $scopeIds = $projects->pluck('finance_scope_id')->push($organization->id)->map(fn ($id) => (int) $id)->unique()->sort()->values();
        $scopes = [];
        foreach ($scopeIds as $scopeId) $scopes[$scopeId] = FinanceScope::query()->lockForUpdate()->findOrFail($scopeId);
        abort_unless(\App\Models\User::query()->whereKey($actor->id)->where('status', 'active')->lockForUpdate()->exists()
            && \App\Models\FinanceScopeMember::query()->where('finance_scope_id', $organization->id)->where('user_id', $actor->id)
                ->where('status', 'active')->lockForUpdate()->exists()
            && app(\App\Infrastructure\Auth\ScopedPermissionReadLock::class)->allows($actor, $organization, 'projects.view'), 404);
        $organization = $scopes[$organization->id];
        $canViewOwners = app(\App\Infrastructure\Auth\ScopedPermissionReadLock::class)->allows($actor, $organization, 'organizations.members.manage');
        abort_if($organization->active_change_id !== null, 409, __('lang.scope_change_in_progress'));

        return Inertia::render('Organizations/ProjectPortfolio', [
            'organization' => ['name' => $organization->name, 'code' => $organization->code, 'status' => $organization->status],
            'can_view_owners' => $canViewOwners,
            'projects' => $projects->map(function (Project $project) use ($entry, $actor, $canViewOwners, $organization, $scopes): array {
                $finance = app(\App\Services\Reports\ProjectPortfolioFinance::class)->forProject($project, $scopes[$project->finance_scope_id], $organization, $actor);
                return [
                'id' => $project->id, 'name' => $project->name, 'code' => $project->code, 'status' => $project->status,
                'entry_url' => $entry->project($actor, $project),
                'finance' => $finance === null ? null : collect($finance)->except('coverage')->all(),
                'coverage' => $finance['coverage'] ?? null,
                'owner' => $canViewOwners && $project->financeScope?->owner
                    ? ['id' => $project->financeScope->owner->id, 'name' => $project->financeScope->owner->name] : null,
            ]; })->values(),
        ]);
        }, attempts: 3);
    }
}
