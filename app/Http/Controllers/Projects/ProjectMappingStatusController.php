<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Project;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class ProjectMappingStatusController extends Controller
{
    public function __invoke(Request $request, Project $project): Response
    {
        $project->loadMissing('financeScope.parent');
        $scope = $project->financeScope;
        $organization = $scope?->parent;
        abort_unless($organization && $organization->type === \App\Enums\FinanceScopeType::Organization, 404);
        $coverage = app(\App\Services\Reports\ProjectMappingCoverage::class)->forProject($project, $organization, $request->user());

        return Inertia::render('Projects/MappingStatus', [
            'project' => ['name' => $project->name, 'code' => $project->code],
            'as_of' => $coverage['as_of'], 'rows' => $coverage['rows'], 'mapped_count' => $coverage['mapped'],
        ]);
    }
}
