<?php

namespace App\Http\Controllers\Organizations;

use App\Contracts\Auth\PermissionProvider;
use App\Enums\FinanceScopeType;
use App\Http\Controllers\Controller;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Services\Scopes\WorkspaceEntryResolver;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class OrganizationProjectPortfolioController extends Controller
{
    public function __invoke(Request $request, FinanceScope $organization): Response
    {
        abort_unless($organization->type === FinanceScopeType::Organization, 404);
        $actor = $request->user();
        $permissions = app(PermissionProvider::class);
        $canViewOwners = $permissions->canInScope($actor, $organization, 'organizations.members.manage');
        $entry = app(WorkspaceEntryResolver::class);
        $entry->prime($actor);
        $projects = Project::query()->whereHas('financeScope', fn ($scope) => $scope->where('parent_scope_id', $organization->id))
            ->with($canViewOwners ? ['financeScope.owner'] : ['financeScope'])->orderBy('name')->get();

        return Inertia::render('Organizations/ProjectPortfolio', [
            'organization' => ['name' => $organization->name, 'code' => $organization->code, 'status' => $organization->status],
            'can_view_owners' => $canViewOwners,
            'projects' => $projects->map(fn (Project $project): array => [
                'id' => $project->id, 'name' => $project->name, 'code' => $project->code, 'status' => $project->status,
                'entry_url' => $entry->project($actor, $project),
                'owner' => $canViewOwners && $project->financeScope?->owner
                    ? ['id' => $project->financeScope->owner->id, 'name' => $project->financeScope->owner->name] : null,
            ])->values(),
        ]);
    }
}
