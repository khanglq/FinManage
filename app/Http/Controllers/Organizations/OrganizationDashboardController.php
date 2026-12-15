<?php

namespace App\Http\Controllers\Organizations;

use App\Enums\FinanceScopeType;
use App\Http\Controllers\Controller;
use App\Models\FinanceCategoryMapping;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Services\Scopes\WorkspaceEntryResolver;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class OrganizationDashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $organization = $this->resolveOrganization($request);
        $entry = app(WorkspaceEntryResolver::class);
        $entry->prime($request->user());
        $projects = Project::query()
            ->whereHas('financeScope', fn ($query) => $query->where('parent_scope_id', $organization->id))
            ->with('financeScope')
            ->orderBy('name')
            ->get(['id', 'finance_scope_id', 'name', 'code', 'status', 'color']);
        $mappingTotal = FinanceCategoryMapping::query()
            ->where('target_scope_id', $organization->id)
            ->count();

        return Inertia::render('Organizations/Show', [
            'organization' => [
                'id' => $organization->id,
                'name' => $organization->name,
                'code' => $organization->code,
                'status' => $organization->status,
            ],
            'summary' => [
                'project_total' => $projects->count(),
                'active_project_total' => $projects->where('status', 'active')->count(),
                'category_mapping_total' => $mappingTotal,
                'direct_finance_enabled' => $organization->status === 'active',
            ],
            'projects' => $projects->map(fn (Project $project): array => [
                'id' => $project->id,
                'name' => $project->name,
                'code' => $project->code,
                'status' => $project->status,
                'color' => $project->color,
                'finance_scope_id' => $project->finance_scope_id,
                'entry_url' => $entry->project($request->user(), $project),
            ])->values(),
            'shortcuts' => [
                'transactions' => $this->organizationPath($organization, '/transactions'),
                'category_mappings' => $this->organizationPath($organization, '/category-mappings'),
                'roll_up_report' => $this->organizationPath($organization, '/roll-up-report'),
            ],
        ]);
    }

    private function resolveOrganization(Request $request): FinanceScope
    {
        $organization = $request->route('organization');

        abort_unless($organization instanceof FinanceScope && $organization->type === FinanceScopeType::Organization, 404);

        return $organization;
    }

    private function organizationPath(FinanceScope $organization, string $path = ''): string
    {
        return "/organizations/{$organization->code}{$path}";
    }
}
